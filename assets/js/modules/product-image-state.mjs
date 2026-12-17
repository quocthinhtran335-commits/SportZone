export const PLACEHOLDER_IMAGE = 'assets/icons/product-placeholder.svg';

let sequence = 0;
const realtimeImages = new Map();
const stateRequests = new Map();
const activeImageRequests = new Map();
let generation = 0;

export function normalizeProductImage(image) {
  return typeof image === 'string' && image.trim() !== '' ? image.trim() : PLACEHOLDER_IMAGE;
}

export function productImageUrl(image) {
  const path = normalizeProductImage(image);
  return new URL(/^(?:images|assets)\//.test(path) ? '../' + path : path, document.baseURI).href;
}

export function paintProductImages(images) {
  if (!images.size) return;
  document.querySelectorAll?.('[data-product-id]').forEach(node => {
    const image = images.get(Number(node.dataset.productId));
    if (!image) return;
    const url = productImageUrl(image);
    if (node.tagName === 'IMG') {
      if (node.hasAttribute?.('srcset')) node.removeAttribute('srcset');
      if (node.src !== url) node.src = url;
    } else {
      node.style.setProperty('--img', 'url(' + JSON.stringify(url) + ')');
    }
  });
}

export function beginStateRequest() {
  return ++sequence;
}

export function registerStateRequest(requestSeq) {
  if (typeof requestSeq === 'number' && Number.isFinite(requestSeq)) {
    stateRequests.set(requestSeq, { settled: false });
  }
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

// WS requests and state snapshots use the same clock. A newer accepted snapshot
// can invalidate an older fetch before JSON arrives or while its image preloads.
export function beginImageSync(productId) {
  const version = ++sequence;
  activeImageRequests.set(productId, version);
  return version;
}

export function isCurrentImageSync(productId, version) {
  return version !== undefined && activeImageRequests.get(productId) === version;
}

export function finishImageSync(productId, version) {
  if (isCurrentImageSync(productId, version)) activeImageRequests.delete(productId);
}

export function recordRealtimeImage(productId, image, seq = ++sequence, previousImage = null) {
  const id = Number(productId);
  if (!Number.isSafeInteger(id) || id <= 0) return null;
  const entry = { image: normalizeProductImage(image), seq, previousImage, reconciled: false };
  realtimeImages.set(id, entry);
  return entry;
}

function listImages(data) {
  const images = new Map();
  // Prefer the catalog image and align all variants to it. A cart-only product
  // can still be synchronized even if it is absent from the active catalog.
  for (const list of [data?.products, data?.cart]) {
    if (!Array.isArray(list)) continue;
    for (const item of list) {
      const id = Number(item?.productId);
      if (Number.isSafeInteger(id) && id > 0 && !images.has(id)) {
        images.set(id, normalizeProductImage(item.image));
      }
    }
  }
  return images;
}

export function reconcileStateImages(data, requestSeq, previousData) {
  const resolved = listImages(data);
  const previous = listImages(previousData);
  const effectiveSeq = typeof requestSeq === 'number' && Number.isFinite(requestSeq)
    ? requestSeq
    : beginStateRequest();
  const changed = new Map();

  for (const [id, image] of resolved) {
    const record = realtimeImages.get(id);
    const active = activeImageRequests.get(id);
    if (active !== undefined && active < effectiveSeq) finishImageSync(id, active);
    let current = image;
    if (record) {
      // Preserve a response older than the realtime fetch. When requests overlap,
      // a repeat of the exact pre-event URL can still be a replay; a distinct
      // newer URL (including a deletion) is not blocked by an older pending request.
      const replay = image === record.previousImage && image !== PLACEHOLDER_IMAGE
        && hasPendingOlderRequest(record.seq);
      if (record.seq > effectiveSeq || replay) {
        current = record.image;
        if (replay && record.seq <= effectiveSeq) record.reconciled = true;
      } else {
        // Outstanding older states cannot reapply this overlay after acceptance.
        realtimeImages.delete(id);
      }
    }
    resolved.set(id, current);
    if (previous.get(id) !== current) changed.set(id, current);
  }

  for (const list of [data?.products, data?.cart]) {
    if (!Array.isArray(list)) continue;
    for (const item of list) {
      const image = resolved.get(Number(item?.productId));
      if (image !== undefined) item.image = image;
    }
  }
  if (Array.isArray(data?.products)) {
    for (const record of realtimeImages.values()) {
      if (record.seq <= effectiveSeq) record.reconciled = true;
    }
  }
  evictReconciledImages();
  return changed;
}

export function getRealtimeImageRecord(productId) {
  return realtimeImages.get(Number(productId)) || null;
}

export function realtimeImageCount() {
  return realtimeImages.size;
}

export function resetProductImageState() {
  realtimeImages.clear();
  stateRequests.clear();
  activeImageRequests.clear();
  generation += 1;
}

export function stateRequestGeneration() {
  return generation;
}
