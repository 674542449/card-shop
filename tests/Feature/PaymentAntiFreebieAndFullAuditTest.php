<?php

namespace Tests\Feature;

use App\Enums\PaymentReviewCode;
use App\Http\Middleware\AdminAuth;
use App\Models\{Admin, ApiToken, Article, ArticleCategory, Blacklist, Card, Category, Coupon, OperationLog, Order, OrderRefund, PaymentReceipt, Product, Setting};
use App\Services\{EpayService, OrderCardReplacementService, OrderFulfilmentService, OrderService, PaymentReconciliationService, RefundService, ShopBackupService};
use Illuminate\Support\Facades\{Artisan, Cache, Hash, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentAntiFreebieAndFullAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function signInAdmin(): Admin
    {
        $admin = Admin::query()->first() ?? Admin::create([
            'username' => 'redteam-admin-' . Str::lower(Str::random(6)),
            'password' => Hash::make('redteam-admin-pass-123456'),
            'role' => 'owner',
            'is_active' => true,
        ]);
        $admin = $admin->fresh();
        $this->withSession([
            'admin_id' => $admin->id,
            'admin_pw' => AdminAuth::passwordFingerprint($admin->password),
            'admin_factor' => (string) ($admin->two_factor_revision ?? ''),
        ]);

        return $admin;
    }

    private function createCatalogProduct(string $price = '100.00', int $stock = 5, string $name = 'Oracle Tokyo PAYG'): Product
    {
        $category = Category::create([
            'name' => 'Oracle Cloud',
            'slug' => 'oci-cat-' . Str::lower(Str::random(6)),
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => 'oci-prod-' . Str::lower(Str::random(6)),
            'description' => '<h3>节点说明</h3><p>东京高质量节点 &amp; 原生 IP</p>',
            'price' => $price,
            'min_quantity' => 1,
            'max_quantity' => 20,
            'is_active' => true,
        ]);
        for ($i = 0; $i < $stock; $i++) {
            Card::create([
                'product_id' => $product->id,
                'content' => 'SECRET-CARD-' . $product->id . '-' . $i,
                'status' => 'unsold',
            ]);
        }

        return $product;
    }

    private function configureEpay(): void
    {
        Setting::set('epay_api_url', 'https://epay.example.test', 'payment');
        Setting::set('epay_merchant_id', '10001', 'payment');
        Setting::set('epay_merchant_key', 'epay-redteam-secret-key', 'payment');
    }

    private function signEpayParams(array $params): array
    {
        unset($params['sign'], $params['sign_type']);
        $filtered = array_filter($params, static fn ($v) => $v !== '' && $v !== null);
        ksort($filtered);
        $parts = [];
        foreach ($filtered as $k => $v) {
            $parts[] = "{$k}={$v}";
        }
        $params['sign'] = md5(implode('&', $parts) . 'epay-redteam-secret-key');
        $params['sign_type'] = 'MD5';

        return $params;
    }

    public function test_anti_freebie_1_stale_expired_order_and_delisted_or_repriced_product_cannot_auto_dispense_cards(): void
    {
        $this->configureEpay();

        // Case A: Attacker hoards a low-price EPay URL, waits days after expiry & price hike, then pays old low price.
        $productA = $this->createCatalogProduct('10.00', 3);
        $staleOrder = app(OrderService::class)->createOrder([
            'product_id' => $productA->id,
            'quantity' => 1,
            'email' => 'hoarder@example.test',
            'query_password' => 'hoarder-pass-123',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.10',
        ]);
        $staleOrder->update(['expires_at' => now()->subHours(5)]);
        $this->assertTrue(app(OrderService::class)->expireOrder($staleOrder));

        // Later, merchant raises product price to 100.00
        $productA->update(['price' => '100.00']);

        $resA = app(OrderFulfilmentService::class)->fulfilFromGateway(
            $staleOrder->order_no,
            'EPAY-STALE-LOWPRICE-01',
            '10.00',
            'epay',
            ['epay_type' => 'alipay']
        );
        $this->assertFalse($resA->wasFulfilled(), 'Stale expired order (>3h) must NOT auto-dispense cards');
        $this->assertSame('expired', $staleOrder->fresh()->status);
        $this->assertTrue($staleOrder->fresh()->requiresPaymentReview());
        $this->assertSame(0, $staleOrder->deliveryCards()->count());

        // Case B: Merchant mispriced a 500.00 item at 0.50 and immediately delisted the product (`is_active = false`).
        // Even within 5 minutes of expiry, paying the expired order must NOT drain unsold cards of a delisted product!
        $productB = $this->createCatalogProduct('0.50', 2);
        $delistedOrder = app(OrderService::class)->createOrder([
            'product_id' => $productB->id,
            'quantity' => 1,
            'email' => 'sniper@example.test',
            'query_password' => 'sniper-pass-123',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.11',
        ]);
        $delistedOrder->update(['expires_at' => now()->subMinutes(2)]);
        $this->assertTrue(app(OrderService::class)->expireOrder($delistedOrder));

        // Merchant spots mistake and delists product immediately
        $productB->update(['is_active' => false, 'price' => '500.00']);

        $resB = app(OrderFulfilmentService::class)->fulfilFromGateway(
            $delistedOrder->order_no,
            'EPAY-DELISTED-SNIPE-01',
            '0.50',
            'epay',
            ['epay_type' => 'alipay']
        );
        $this->assertFalse($resB->wasFulfilled(), 'Delisted/repriced product must NOT auto-dispense cards on expired order');
        $this->assertSame(0, $delistedOrder->deliveryCards()->count());
        $this->assertSame(2, Card::where('product_id', $productB->id)->where('status', 'unsold')->count());
    }

    public function test_anti_freebie_2_deleted_or_deactivated_single_use_coupon_cannot_be_redeemed_multiple_times_via_expired_orders(): void
    {
        $this->signInAdmin();
        $this->configureEpay();

        $product = $this->createCatalogProduct('100.00', 5);
        $coupon = Coupon::create([
            'code' => 'VIP-FREE-ONCE',
            'type' => 'fixed',
            'value' => '99.99',
            'min_amount' => '10.00',
            'max_uses' => 1,
            'is_active' => true,
        ]);

        // Attacker creates Order 1 (0.01 CNY) with the single-use coupon, then lets it expire so used_count drops back to 0.
        $hoardedOrder = app(OrderService::class)->createOrder([
            'product_id' => $product->id,
            'quantity' => 1,
            'email' => 'coupon-abuser@example.test',
            'query_password' => 'coupon-pass-123',
            'coupon_code' => 'VIP-FREE-ONCE',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.21',
        ]);
        $this->assertSame('0.01', $hoardedOrder->total_amount);
        $hoardedOrder->update(['expires_at' => now()->subMinute()]);
        $this->assertTrue(app(OrderService::class)->expireOrder($hoardedOrder));
        $this->assertSame(0, $coupon->fresh()->used_count);

        // Attacker creates Order 2 and pays 0.01 immediately -> legitimately consumes the 1/1 coupon use.
        $paidOrder = app(OrderService::class)->createOrder([
            'product_id' => $product->id,
            'quantity' => 1,
            'email' => 'coupon-abuser2@example.test',
            'query_password' => 'coupon-pass-123',
            'coupon_code' => 'VIP-FREE-ONCE',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.22',
        ]);
        $this->assertTrue(app(OrderFulfilmentService::class)->fulfilFromGateway(
            $paidOrder->order_no,
            'EPAY-COUPON-LEGIT-1',
            '0.01',
            'epay',
            ['epay_type' => 'alipay']
        )->wasFulfilled());
        $this->assertSame(1, $coupon->fresh()->used_count);

        // Admin API must refuse physical deletion of a coupon already referenced by orders (preventing nullOnDelete amnesia).
        $this->deleteJson('/api/' . admin_path() . '/coupons/' . $coupon->id)
            ->assertStatus(422);

        // Even if coupon_id were nulled in DB (legacy deleted coupon) OR coupon is deactivated (`is_active = false`),
        // paying 0.01 on the hoarded expired order must NEVER auto-fulfil!
        $coupon->update(['is_active' => false, 'max_uses' => 0]);
        $deactivatedAttempt = app(OrderFulfilmentService::class)->fulfilFromGateway(
            $hoardedOrder->order_no,
            'EPAY-COUPON-INACTIVE-2',
            '0.01',
            'epay',
            ['epay_type' => 'alipay']
        );
        $this->assertFalse($deactivatedAttempt->wasFulfilled(), 'Deactivated coupon must not be reclaimed by expired order');
        $this->assertSame(0, $hoardedOrder->deliveryCards()->count());

        // Simulate legacy nullOnDelete state (`coupon_id = null` while `discount_amount = 99.99`)
        $hoardedOrder2 = app(OrderService::class)->createOrder([
            'product_id' => $product->id,
            'quantity' => 1,
            'email' => 'coupon-abuser3@example.test',
            'query_password' => 'coupon-pass-123',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.23',
        ]);
        $hoardedOrder2->update([
            'total_amount' => '0.01',
            'discount_amount' => '99.99',
            'coupon_id' => null,
            'status' => 'expired',
            'expires_at' => now()->subMinutes(5),
        ]);
        Card::where('order_id', $hoardedOrder2->id)->update(['status' => 'unsold', 'order_id' => null]);

        $nullCouponAttempt = app(OrderFulfilmentService::class)->fulfilFromGateway(
            $hoardedOrder2->order_no,
            'EPAY-COUPON-NULL-3',
            '0.01',
            'epay',
            ['epay_type' => 'alipay']
        );
        $this->assertFalse($nullCouponAttempt->wasFulfilled(), 'Expired discounted order with missing coupon_id must not auto-fulfil');
        $this->assertSame(PaymentReviewCode::CouponUnavailable->value, $hoardedOrder2->fresh()->payment_review_code);
    }

    public function test_anti_freebie_3_expire_order_preserves_locked_stock_and_coupon_when_payment_receipt_already_arrived(): void
    {
        $this->configureEpay();
        $product = $this->createCatalogProduct('100.00', 1); // Only 1 card in stock!
        $coupon = Coupon::create([
            'code' => 'LAST-CARD-COUPON',
            'type' => 'fixed',
            'value' => '90.00',
            'min_amount' => '50.00',
            'max_uses' => 1,
            'is_active' => true,
        ]);

        $order = app(OrderService::class)->createOrder([
            'product_id' => $product->id,
            'quantity' => 1,
            'email' => 'paid-review@example.test',
            'query_password' => 'paid-review-123',
            'coupon_code' => 'LAST-CARD-COUPON',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.31',
        ]);
        $this->assertSame('10.00', $order->total_amount);

        // Buyer pays full 10.00 via wxpay instead of alipay -> BindingMismatch review (money collected, receipt recorded).
        $res = app(OrderFulfilmentService::class)->fulfilFromGateway(
            $order->order_no,
            'EPAY-WXPAY-COLLECTED',
            '10.00',
            'epay',
            ['epay_type' => 'wxpay']
        );
        $this->assertFalse($res->wasFulfilled());
        $this->assertSame('EPAY-WXPAY-COLLECTED', $order->fresh()->payment_no);

        // 30 minutes pass; expireOrder runs. Because real funds were collected and await operator review,
        // it MUST NOT release the buyer's locked card or free the single-use coupon slot!
        $order->update(['expires_at' => now()->subMinute()]);
        $this->assertFalse(app(OrderService::class)->expireOrder($order->fresh()));
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(1, Card::where('order_id', $order->id)->where('status', 'locked')->count());
        $this->assertSame(1, $coupon->fresh()->used_count);
    }

    public function test_anti_freebie_4_partial_refund_caps_replaceable_card_slots_and_blocks_double_card_arbitrage(): void
    {
        Setting::set('refund_enabled', '1', 'order');
        $admin = $this->signInAdmin();
        $product = $this->createCatalogProduct('100.00', 10);

        $order = app(OrderService::class)->createOrder([
            'product_id' => $product->id,
            'quantity' => 4,
            'email' => 'refund-arb@example.test',
            'query_password' => 'refund-arb-123',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.41',
        ]);
        $this->configureEpay();
        $this->assertTrue(app(OrderFulfilmentService::class)->fulfilFromGateway(
            $order->order_no,
            'EPAY-FULL-400',
            '400.00',
            'epay',
            ['epay_type' => 'alipay']
        )->wasFulfilled());

        // Buyer gets 300.00 refunded (3 out of 4 cards refunded; net paid = 100.00 = 1 card).
        $refunds = app(RefundService::class);
        $r = $refunds->request($order->fresh(), '300.00', '退掉其中 3 张');
        $r = $refunds->transition($r, 'approved', null, '批准', $admin->id);
        $refunds->transition($r, 'completed', 'REF-300-OK', '已打款', $admin->id);

        $deliveredIds = $order->fresh()->deliveryCards()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertCount(4, $deliveredIds);

        // Attempting to replace all 4 cards (or 2 cards) when net retained payment only covers 1 card must be rejected!
        $replacer = app(OrderCardReplacementService::class);
        try {
            $replacer->replace($order->fresh(), array_slice($deliveredIds, 0, 2), '企图超额换 2 张新卡', (string) Str::uuid(), $admin);
            $this->fail('Expected replacement of 2 cards with only 1 card worth of net payment to fail.');
        } catch (\App\Exceptions\CheckoutException $e) {
            $this->assertStringContainsString('退款', $e->getMessage());
        }

        // Replacing 1 card (within net retained 100.00) succeeds.
        $okReplacement = $replacer->replace($order->fresh(), [$deliveredIds[0]], '正常更换未退的 1 张卡', (string) Str::uuid(), $admin);
        $this->assertCount(1, $okReplacement->items);
    }

    public function test_anti_freebie_5_reconciliation_rejects_boolean_amount_and_foreign_currency(): void
    {
        $this->configureEpay();
        $product = $this->createCatalogProduct('1.00', 3);
        $order = app(OrderService::class)->createOrder([
            'product_id' => $product->id,
            'quantity' => 1,
            'email' => 'recon-type-strict@example.test',
            'query_password' => 'return-pass-123',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.51',
        ]);

        // 1. Reconciliation must NEVER coerce JSON boolean `money: true` into `"1"` -> `"1.00"` to fulfil a ¥1.00 order!
        Http::fake([
            'epay.example.test/*' => Http::sequence()
                ->push([
                    'code' => 1,
                    'pid' => '10001',
                    'out_trade_no' => $order->order_no,
                    'type' => 'alipay',
                    'status' => 1,
                    'money' => true,
                    'trade_no' => 'EPAY-BOOL-SPOOF',
                ])
                ->push([
                    'code' => 1,
                    'pid' => '10001',
                    'out_trade_no' => $order->order_no,
                    'type' => 'alipay',
                    'status' => 1,
                    'money' => '1.00',
                    'currency' => 'USD',
                    'trade_no' => 'EPAY-CURRENCY-SPOOF',
                ]),
        ]);
        try {
            app(PaymentReconciliationService::class)->sync($order->fresh());
            $this->fail('Expected boolean money field in reconciliation response to be rejected.');
        } catch (\RuntimeException) {
            // Expected rejection
        }
        try {
            app(PaymentReconciliationService::class)->sync($order->fresh());
            $this->fail('Expected non-CNY currency field in reconciliation response to be rejected.');
        } catch (\RuntimeException) {
            // Expected rejection
        }
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(0, $order->deliveryCards()->count());
    }

    public function test_backend_pagination_overflow_2fa_cli_reset_timezone_and_blacklist_null_source_bugs(): void
    {
        $admin = $this->signInAdmin();
        $this->createCatalogProduct('20.00', 2);

        // 1. Huge page number must return 422 (NOT PHP 8.5 float-to-int 500 ErrorException)
        $this->getJson('/?page=1000000000000000000')->assertStatus(422);
        $this->getJson('/api/' . admin_path() . '/orders?page=1000000000000000000')->assertStatus(422);

        // 2. Year 0000 date filter must return 422 (NOT PostgreSQL SQLSTATE[22008] 500)
        $this->getJson('/api/' . admin_path() . '/orders?date_from=0000-01-01')->assertStatus(422);
        $this->getJson('/api/' . admin_path() . '/logs?start_date=0000-01-01')->assertStatus(422);

        // 3. Editing coupon with ISO-8601 UTC 'Z' string must convert to Asia/Shanghai (NOT shift 8h backward)
        $coupon = Coupon::create([
            'code' => 'TZ-CHECK',
            'type' => 'fixed',
            'value' => '5.00',
            'min_amount' => '10.00',
            'max_uses' => 10,
            'starts_at' => '2026-12-05 09:00:00',
            'expires_at' => '2026-12-05 15:00:00',
            'is_active' => true,
        ]);
        // 2026-12-05T07:00:00.000000Z == 2026-12-05 15:00:00 Asia/Shanghai
        $this->putJson('/api/' . admin_path() . '/coupons/' . $coupon->id, [
            'code' => 'TZ-CHECK',
            'type' => 'fixed',
            'value' => 5,
            'min_amount' => 10,
            'max_uses' => 10,
            'starts_at' => '2026-12-05 10:00:00',
            'expires_at' => '2026-12-05T07:00:00.000000Z',
            'is_active' => true,
        ])->assertOk();
        $this->assertSame('2026-12-05 15:00:00', $coupon->fresh()->expires_at->format('Y-m-d H:i:s'));

        // 4. `admin:2fa-reset` CLI command must succeed (exit 0) and write audit log without NOT NULL crash
        $exitCode = Artisan::call('admin:2fa-reset', ['username' => $admin->username, '--force' => true]);
        $this->assertSame(0, $exitCode);
        $this->assertTrue(OperationLog::where('admin_id', $admin->id)->where('action', '重置双重验证')->exists());
        // Re-authenticate because admin:2fa-reset bumps session_version to revoke prior sessions
        $this->signInAdmin();

        // 5. Legacy manual blacklist (`source IS NULL`) must NOT be bypassed by `honeypot_whitelist`
        \Illuminate\Support\Facades\DB::table('blacklists')->insert([
            'type' => 'ip',
            'value' => '198.51.100.200',
            'reason' => '历史手动永久封禁',
            'source' => null,
            'expires_at' => null,
            'created_at' => now(),
        ]);
        Cache::store('redis')->forget('blacklist:ip:' . md5('198.51.100.200'));
        Setting::set('blacklist_enabled', '1', 'security');
        Setting::set('honeypot_whitelist', '198.51.100.0/24', 'security');
        $this->assertTrue(Blacklist::isBlocked('198.51.100.200'));

        // 6. API Token `allowed_ips` must reject `/0` wildcard CIDR and match IPv4-mapped IPv6 `::ffff:`
        $this->postJson('/api/' . admin_path() . '/api-tokens', [
            'name' => 'Wildcard Token',
            'allowed_ips' => ['0.0.0.0/0'],
        ])->assertStatus(422);

        $plainToken = 'cardshop_live_' . Str::random(32);
        ApiToken::create([
            'name' => 'Mapped IPv6 Token',
            'token' => hash('sha256', $plainToken),
            'scopes' => ['products:read'],
            'allowed_ips' => ['::ffff:198.51.100.77'],
            'is_active' => true,
        ]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->withToken($plainToken)
            ->getJson('/api/v1/products')
            ->assertOk();

        // 7. SMTP settings must reject invalid mail_from_address and cloud metadata / SSRF mail_host
        $this->postJson('/api/' . admin_path() . '/settings', [
            'mail_from_address' => 'not-an-email-address',
        ])->assertStatus(422);
        $this->postJson('/api/' . admin_path() . '/settings', [
            'mail_host' => '169.254.169.254',
        ])->assertStatus(422);
    }

    public function test_storefront_cursor_pagination_end_and_article_views_timestamp_and_verify_only_keyring(): void
    {
        $product = $this->createCatalogProduct('50.00', 3);
        $cat = ArticleCategory::create(['name' => '教程', 'slug' => 'tutorials-' . uniqid(), 'is_active' => true]);
        $pastTime = now()->subDays(5)->startOfSecond();
        $article = Article::create([
            'article_category_id' => $cat->id,
            'title' => '甲骨文指南',
            'slug' => '甲骨文云指南',
            'summary' => null,
            'content' => '<h3>第一步</h3><p>登录控制台 &rarr; 检查网络</p>' . "\n\n<p>[[product:{$product->id}]]</p>",
            'is_published' => true,
        ]);
        Article::whereKey($article->id)->update(['updated_at' => $pastTime]);

        // 1. Viewing article increments views WITHOUT mutating updated_at, and sitemap percent-encodes Unicode slug
        $this->get('/articles/' . rawurlencode('甲骨文云指南'))->assertOk();
        $freshArticle = $article->fresh();
        $this->assertSame(1, $freshArticle->views);
        $this->assertSame($pastTime->toDateTimeString(), $freshArticle->updated_at->toDateTimeString());

        $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString(rawurlencode('甲骨文云指南'), $sitemap);

        // 2. Article list on mall/minimal/modern falls back to content excerpt when summary is null, with spacing & entity decoding
        foreach (['mall', 'minimal', 'modern'] as $theme) {
            Setting::set('site_theme', $theme, 'site');
            $listHtml = $this->get('/articles')->assertOk()->getContent();
            $this->assertStringContainsString('第一步 登录控制台 → 检查网络', $listHtml, "Missing decoded fallback excerpt on {$theme}");
        }

        // 3. Order cursor pagination (`POST /order/query/page`) when earlier match already authenticated session
        // and final batch has 0 matches + hasMore=false must render empty batch result (200), NOT redirect with "密码错误"!
        $email = 'cursor-end@example.test';
        $myPass = 'my-valid-pass-123';
        // Older unindexed orders with different password (batch 2: 0 matches, hasMore = false)
        for ($i = 0; $i < 3; $i++) {
            Order::create([
                'order_no' => 'OLD-OTHER-' . $i . '-' . Str::upper(Str::random(4)),
                'product_id' => $product->id,
                'email' => $email,
                'query_password' => Hash::make('other-old-pass-' . $i),
                'query_password_key' => null,
                'quantity' => 1,
                'unit_price' => '50.00',
                'total_amount' => '50.00',
                'discount_amount' => '0.00',
                'payment_method' => 'alipay',
                'status' => 'expired',
                'ip' => '198.51.100.90',
                'expires_at' => now()->subDays(3),
            ]);
        }
        // 8 unindexed orders that exhaust MAX_BCRYPT_CHECKS in batch 1 + 1 newest matching order!
        for ($i = 0; $i < 8; $i++) {
            Order::create([
                'order_no' => 'MID-OTHER-' . $i . '-' . Str::upper(Str::random(4)),
                'product_id' => $product->id,
                'email' => $email,
                'query_password' => Hash::make('mid-other-pass-' . $i),
                'query_password_key' => null,
                'quantity' => 1,
                'unit_price' => '50.00',
                'total_amount' => '50.00',
                'discount_amount' => '0.00',
                'payment_method' => 'alipay',
                'status' => 'expired',
                'ip' => '198.51.100.90',
                'expires_at' => now()->subDays(2),
            ]);
        }
        Order::create([
            'order_no' => 'NEWEST-MINE-' . Str::upper(Str::random(4)),
            'product_id' => $product->id,
            'email' => $email,
            'query_password' => Hash::make($myPass),
            'query_password_key' => Order::passwordKey($email, $myPass),
            'quantity' => 1,
            'unit_price' => '50.00',
            'total_amount' => '50.00',
            'discount_amount' => '0.00',
            'payment_method' => 'alipay',
            'status' => 'paid',
            'paid_at' => now(),
            'ip' => '198.51.100.90',
            'expires_at' => now()->addMinutes(10),
        ]);

        // Batch 1 finds NEWEST-MINE and sets hasMore = true
        $this->post('/order/query', ['email' => $email, 'query_password' => $myPass])
            ->assertOk()
            ->assertSee('NEWEST-MINE-');

        // Batch 2 checks remaining 3 + 1 orders (0 matches, hasMore = false) -> must return 200 (NOT 302 with error!)
        $this->post('/order/query/page')
            ->assertOk()
            ->assertDontSee('邮箱或查询密码错误');

        // 4. `shop:restore --verify-only` must check keyring compatibility and fail when keyring mismatches
        $mismatchService = new class extends ShopBackupService {
            public function validate(string $archive): array
            {
                return [
                    'version' => 1,
                    'created_at' => now()->toIso8601String(),
                    'secrets' => [
                        'keyring_id' => 'mismatched-foreign-keyring',
                        'version_ids' => ['v99'],
                        'version_fingerprints' => ['v99' => str_repeat('f', 64)],
                    ],
                    'files' => ['database.dump' => ['size' => 10, 'sha256' => str_repeat('0', 64)]],
                ];
            }
        };
        $this->instance(ShopBackupService::class, $mismatchService);
        $tmpArchive = tempnam(sys_get_temp_dir(), 'shop-restore-verify-');
        try {
            $exit = Artisan::call('shop:restore', ['archive' => $tmpArchive, '--verify-only' => true]);
            $this->assertSame(1, $exit, 'shop:restore --verify-only must return FAILURE when keyring mismatches');
            $this->assertStringContainsString('独立密钥', Artisan::output());
        } finally {
            if ($tmpArchive && is_file($tmpArchive)) {
                @unlink($tmpArchive);
            }
        }
    }

    public function test_expired_order_late_payment_blocks_auto_delivery_when_coupon_discount_or_scope_was_tightened(): void
    {
        $product = $this->createCatalogProduct('100.00', 3);
        $otherProduct = $this->createCatalogProduct('50.00', 2);
        $coupon = Coupon::create([
            'code' => 'MISTAKE99',
            'type' => 'fixed',
            'value' => '99.99',
            'min_amount' => '0.00',
            'max_uses' => 10,
            'is_active' => true,
        ]);

        $orderService = app(OrderService::class);
        $orderA = $orderService->createOrder([
            'product_id' => $product->id,
            'email' => 'late-coupon-a@example.test',
            'query_password' => 'Pass123456',
            'quantity' => 1,
            'coupon_code' => 'MISTAKE99',
            'payment_method' => 'alipay',
            'ip' => '198.51.100.101',
        ]);
        $this->assertSame('0.01', (string) $orderA->total_amount);

        // Order expires -> releases card & coupon slot
        Order::whereKey($orderA->id)->update(['expires_at' => now()->subMinutes(5)]);
        $this->assertTrue($orderService->expireOrder($orderA));
        $this->assertSame('expired', $orderA->fresh()->status);

        // Operator fixes the mistakenly oversized coupon discount (99.99 -> 10.00) while keeping coupon active
        $coupon->update(['value' => '10.00']);

        $fulfilment = app(OrderFulfilmentService::class);
        $resA = $fulfilment->fulfilFromGateway($orderA->order_no, 'TRADE-LATE-COUPON-1', '0.01', 'epay', ['epay_type' => 'alipay']);
        $this->assertSame('refused', $resA->status);
        $this->assertTrue($resA->needsOperatorAttention);
        $this->assertSame('expired', $orderA->fresh()->status);
        $this->assertSame(0, Card::where('product_id', $product->id)->where('status', 'sold')->count());

        // Also verify product_id scope tightening on an expired order is refused
        $coupon->update(['value' => '99.99', 'product_id' => $otherProduct->id]);
        $resScope = $fulfilment->fulfilFromGateway($orderA->order_no, 'TRADE-LATE-COUPON-2', '0.01', 'epay', ['epay_type' => 'alipay']);
        $this->assertSame('refused', $resScope->status);
        $this->assertSame(0, Card::where('product_id', $product->id)->where('status', 'sold')->count());
    }
}
