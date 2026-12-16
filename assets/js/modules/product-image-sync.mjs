const CHUNK_SIZE = 50;
const MAX_ATTEMPTS = 3;

function validIds(ids) {
  return [...new Set(ids)].filter(id => Number.isSafeInteger(id) && id > 0);
}

function chunks(ids) {
  const result = [];
  for (let i = 0; i < ids.length; i += CHUNK_SIZE) result.push(ids.slice(i, i + CHUNK_SIZE));
  return result;
}

function delay(ms) {
  return new Promise(resolve => setTimeout(resolve, ms));
}

async function fetchChunk(ids, fetcher) {
  const url = `../api/index.php?action=product_images&ids=${encodeURIComponent(ids.join(','))}`;
  for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
    let response;
    try {
      response = await fetcher(url, { credentials: 'same-origin', cache: 'no-store' });
    } catch (error) {
      if (attempt === MAX_ATTEMPTS) throw error;
      await delay(100 * attempt);
      continue;
    }

    if (response.status >= 500 && attempt < MAX_ATTEMPTS) {
      await delay(100 * attempt);
      continue;
    }
    if (!response.ok) return null;

    try {
      const result = await response.json();
      if (!result?.ok) return null;
      const rows = Array.isArray(result.data) ? result.data : Object.values(result.data || {});
      return rows.filter(row => {
        const id = Number(row?.productId);
        return Number.isSafeInteger(id) && ids.includes(id);
      });
    } catch {
      return null;
    }
  }
  return null;
}

export async function syncProductImages(ids, onRows, fetcher = fetch) {
  const groups = chunks(validIds(ids));
  await Promise.all(groups.map(async group => {
    try {
      const rows = await fetchChunk(group, fetcher);
      if (rows) onRows(rows);
    } catch (error) {
      if (typeof console !== 'undefined' && console.debug) console.debug('SportZone realtime image sync', error);
    }
  }));
}

export { chunks, validIds };
