export const PLACEHOLDER_IMAGE = 'assets/icons/product-placeholder.svg';

let sequence = 0;
const realtimeImages = new Map();

export function normalizeProductImage(image) {
  return typeof image === 'string' && image.trim() !== '' ? image.trim() : PLACEHOLDER_IMAGE;
}

export function beginStateRequest() {
  sequence += 1;
  return sequence;
}

export function recordRealtimeImage(productId, image) {
  const id = Number(productId);
  if (!Number.isSafeInteger(id) || id <= 0) return null;
  sequence += 1;
  const entry = { image: normalizeProductImage(image), seq: sequence };
  realtimeImages.set(id, entry);
  return entry;
}

export function reconcileStateImages(data, requestSeq) {
  if (!data || typeof data !== 'object') return;
  const effectiveSeq = typeof requestSeq === 'number' && Number.isFinite(requestSeq)
    ? requestSeq
    : beginStateRequest();
  const seenIds = new Set();

  const applyToList = items => {
    if (!Array.isArray(items)) return;
    for (const item of items) {
      const id = Number(item?.productId);
      if (!Number.isSafeInteger(id) || id <= 0) continue;
      seenIds.add(id);
      const record = realtimeImages.get(id);
      if (record && record.seq > effectiveSeq) {
        item.image = record.image;
      }
    }
  };

  applyToList(data.products);
  applyToList(data.cart);

  if (Array.isArray(data.products)) {
    for (const [id, record] of realtimeImages) {
      if (record.seq <= effectiveSeq) realtimeImages.delete(id);
    }
  } else {
    for (const id of seenIds) {
      const record = realtimeImages.get(id);
      if (record && record.seq <= effectiveSeq) realtimeImages.delete(id);
    }
  }
}

export function getRealtimeImageRecord(productId) {
  return realtimeImages.get(Number(productId)) || null;
}

export function realtimeImageCount() {
  return realtimeImages.size;
}

export function resetProductImageState() {
  sequence = 0;
  realtimeImages.clear();
}
