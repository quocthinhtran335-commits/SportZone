import assert from 'node:assert/strict';
import test from 'node:test';
import { syncProductImages } from '../../assets/js/modules/product-image-sync.mjs';

function response(rows, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: async () => ({ ok: true, data: rows }) };
}

for (const [count, expectedRequests, expectedSizes] of [
  [0, 0, []],
  [1, 1, [1]],
  [50, 1, [50]],
  [51, 2, [50, 1]],
  [126, 3, [50, 50, 26]],
]) {
  test(`${count} IDs use ${expectedRequests} request(s)`, async () => {
    const ids = Array.from({ length: count }, (_, i) => i + 1);
    const requested = [];
    await syncProductImages(ids, () => {}, async url => {
      requested.push(url);
      return response([]);
    });
    assert.equal(requested.length, expectedRequests);
    assert.deepEqual(requested.map(url => Number(new URL(url, 'http://localhost').searchParams.get('ids').split(',').length)), expectedSizes);
  });
}

test('filters invalid and duplicate IDs before batching', async () => {
  const requested = [];
  await syncProductImages([1, 1, 0, -1, NaN, '2', 2], () => {}, async url => {
    requested.push(url);
    return response([]);
  });
  assert.equal(requested.length, 1);
  assert.equal(new URL(requested[0], 'http://localhost').searchParams.get('ids'), '1,2');
});

test('one product-image event synchronizes only that product', async () => {
  const requested = [];
  await syncProductImages([126], () => {}, async url => {
    requested.push(url);
    return response([]);
  });
  assert.equal(requested.length, 1);
  assert.equal(new URL(requested[0], 'http://localhost').searchParams.get('ids'), '126');
});

test('a reconnect sync refreshes an image in the final chunk', async () => {
  const ids = Array.from({ length: 126 }, (_, i) => i + 1);
  let finalImage = 'images/old.jpg';
  const applied = [];
  const fetcher = async url => {
    const requestedIds = new URL(url, 'http://localhost').searchParams.get('ids').split(',').map(Number);
    return response(requestedIds.map(productId => ({ productId, image: productId === 126 ? finalImage : 'images/other.jpg' })));
  };

  await syncProductImages(ids, rows => applied.push(...rows), fetcher);
  assert.equal(applied.find(row => row.productId === 126).image, 'images/old.jpg');

  finalImage = 'images/new.jpg';
  applied.length = 0;
  await syncProductImages(ids, rows => applied.push(...rows), fetcher);
  assert.equal(applied.find(row => row.productId === 126).image, 'images/new.jpg');
});

test('retries transient failures per group and does not retry bad requests', async () => {
  const attempts = new Map();
  const ids = Array.from({ length: 51 }, (_, i) => i + 1);
  await syncProductImages(ids, () => {}, async url => {
    const key = new URL(url, 'http://localhost').searchParams.get('ids');
    const count = (attempts.get(key) || 0) + 1;
    attempts.set(key, count);
    if (key.startsWith('1,') && count === 1) throw new Error('temporary network failure');
    if (key === '51') return response([], 422);
    return response([]);
  });
  assert.equal(attempts.get(Array.from({ length: 50 }, (_, i) => i + 1).join(',')), 2);
  assert.equal(attempts.get('51'), 1);
});

test('retries only current IDs after a 500 or thrown error', async () => {
  const currentVersion = new Map([[1, 1], [2, 1]]);
  const snapshot = new Map([[1, 1], [2, 1]]);
  const requested = [];
  let attempt = 0;

  await syncProductImages(
    [1, 2],
    () => {},
    async url => {
      requested.push(new URL(url, 'http://localhost').searchParams.get('ids'));
      attempt += 1;
      if (attempt === 1) {
        currentVersion.set(1, 2); // ID 1 is superseded before retry.
        return response([], 500);
      }
      return response([{ productId: 2, image: 'images/2.jpg' }]);
    },
    {
      versions: snapshot,
      isCurrent: (id, ver) => currentVersion.get(id) === ver,
    },
  );

  assert.deepEqual(requested, ['1,2', '2']);
});

test('skips retry completely when all IDs in a chunk become stale', async () => {
  const currentVersion = new Map([[1, 1]]);
  const snapshot = new Map([[1, 1]]);
  const requested = [];

  await syncProductImages(
    [1],
    () => {},
    async url => {
      requested.push(new URL(url, 'http://localhost').searchParams.get('ids'));
      currentVersion.set(1, 2); // Superseded while request is in flight.
      throw new Error('network glitch');
    },
    {
      versions: snapshot,
      isCurrent: (id, ver) => currentVersion.get(id) === ver,
    },
  );

  assert.deepEqual(requested, ['1']);
});

test('drops stale rows on JSON receipt even if fetch succeeded', async () => {
  const currentVersion = new Map([[1, 1], [2, 1]]);
  const snapshot = new Map([[1, 1], [2, 1]]);
  const applied = [];

  await syncProductImages(
    [1, 2],
    rows => applied.push(...rows),
    async () => {
      currentVersion.set(1, 2); // ID 1 superseded while fetch was in flight.
      return response([
        { productId: 1, image: 'images/stale-1.jpg' },
        { productId: 2, image: 'images/fresh-2.jpg' },
      ]);
    },
    {
      versions: snapshot,
      isCurrent: (id, ver) => currentVersion.get(id) === ver,
    },
  );

  assert.deepEqual(applied, [{ productId: 2, image: 'images/fresh-2.jpg' }]);
});
