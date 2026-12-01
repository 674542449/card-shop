import { test } from 'node:test';
import assert from 'node:assert/strict';
import { toShanghaiDateTimeString, isRequestCanceled } from '../src/utils/orderMeta.js';

test('toShanghaiDateTimeString converts ISO-8601 UTC timestamps to Asia/Shanghai YYYY-MM-DD HH:mm:ss', () => {
  assert.equal(toShanghaiDateTimeString(null), null);
  assert.equal(toShanghaiDateTimeString(''), null);
  assert.equal(toShanghaiDateTimeString('2026-12-05 15:30'), '2026-12-05 15:30:00');
  assert.equal(toShanghaiDateTimeString('2026-12-05 15:30:45'), '2026-12-05 15:30:45');
  assert.equal(toShanghaiDateTimeString('2026-12-05T07:30:00.000Z'), '2026-12-05 15:30:00');
});

test('isRequestCanceled recognizes Axios CanceledError and DOM AbortError', () => {
  assert.equal(isRequestCanceled(null), false);
  assert.equal(isRequestCanceled(new Error('Network Error')), false);
  assert.equal(isRequestCanceled({ code: 'ERR_CANCELED', name: 'CanceledError' }), true);
  assert.equal(isRequestCanceled({ name: 'AbortError' }), true);
});
