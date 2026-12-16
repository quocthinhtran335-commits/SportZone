export const PLACEHOLDER_IMAGE = 'assets/icons/product-placeholder.svg';

let sequence = 0;
const realtimeImages = new Map();
const stateRequests = new Map();
let generation = 0;

export function normalizeProductImage(image) {
  return typeof image === 'string' && image.trim() !== '' ? image.trim() : PLACEHOLDER_IMAGE;
}

export function beginStateRequest() {
  sequence += 1;
  return sequence;
}

export function registerStateRequest(requestSeq) {
  if (typeof requestSeq === 'number' && Number.isFinite(requestSeq)) {
    stateRequests.set(requestSeq, { settled: false });
  }
  return requestSeq;
}

export function settleStateRequest(requestSeq) {
  const request = stateRequests.get(requestSeq);
  if (request) request.settled = true;
}

function hasPendingOlderRequest(imageSeq) {
  for (const [requestSeq, request] of stateRequests) {
    if (!request.settled && requestSeq < imageSeq) return true;
  }
  return false;
}

function evictReconciledImages() {
  for (const [id, record] of realtimeImages) {
    if (record.reconciled && !hasPendingOlderRequest(record.seq)) realtimeImages.delete(id);
  }
}

export function completeStateRequest(requestSeq) {
  if (!stateRequests.delete(requestSeq)) return;
  evictReconciledImages();
}

export function recordRealtimeImage(productId, image) {
  const id = Number(productId);
  if (!Number.isSafeInteger(id) || id <= 0) return null;
  sequence += 1;
  const entry = { image: normalizeProductImage(image), seq: sequence, reconciled: false };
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
      if (record) {
        const pendingOlderRequest = hasPendingOlderRequest(record.seq);
        if (record.seq > effectiveSeq || pendingOlderRequest) item.image = record.image;
        if (record.seq <= effectiveSeq) record.reconciled = true;
      }
    }
  };

  applyToList(data.products);
  applyToList(data.cart);

  if (Array.isArray(data.products)) {
    for (const record of realtimeImages.values()) {
      if (record.seq <= effectiveSeq) record.reconciled = true;
    }
    evictReconciledImages();
  } else {
    for (const id of seenIds) {
      const record = realtimeImages.get(id);
      if (record && record.reconciled && !hasPendingOlderRequest(record.seq)) realtimeImages.delete(id);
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
  stateRequests.clear();
  generation += 1;
}

export function stateRequestGeneration() {
  return generation;
}
