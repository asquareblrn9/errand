import { newIdempotencyKey } from '../walletService';

it('makes keys the API accepts, unique per attempt', () => {
  const keys = new Set(Array.from({ length: 200 }, newIdempotencyKey));
  expect(keys.size).toBe(200);
  for (const k of keys) expect(k).toMatch(/^[A-Za-z0-9_-]{8,100}$/);
});
