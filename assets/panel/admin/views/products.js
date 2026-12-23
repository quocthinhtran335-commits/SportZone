// Chức năng 12 — Sản phẩm, dụng cụ, phụ kiện. Biến thể mang giá/tồn; tồn kho của biến thể đã có chỉ đổi ở mục Kho.
import { api, html, raw, mount, $, $$, openDialog, toast, money, num, dt, table, pager, field, textarea, select, catOptions, meta, resetMeta, thumb, productBadge, slugify,
  PRODUCT_STATUS, TARGET_LABEL } from '../../shared/core.js';
import { loadRegion } from '../../shared/load-region.js';

const newVariant = (price = '') => ({ variant_id: null, sku: '', size: '', color: '', price, compare_at_price: '', weight_grams: 0, stock: 0, is_active: true });
const sizeLabel = v => v.size + (v.color !== 'DEFAULT' ? ' / ' + v.color : '');

export default {
  async render({ root, refreshBadges }) {
    let m = await meta();
    const st = { page: 1, q: '', category: '', brand: '', status: '' };
    mount(root, html`<div id="pd-hint"></div><div class="panel"><div id="pd-filters"></div><div id="pd-list"></div></div>`);
    const list = $('#pd-list', root);

    function filters() {
      mount($('#pd-filters', root), html`<div class="filters">
        ${field('Tìm sản phẩm', 'q', { value: st.q, cls: 'grow', attrs: 'type="search" placeholder="Tên, slug hoặc SKU…" autocomplete="off"' })}
        ${select('Danh mục', 'category', catOptions(m.categories), st.category)}
        ${select('Thương hiệu', 'brand', [['', 'Tất cả thương hiệu'], ...m.brands.map(b => [b.id, b.name])], st.brand)}
        ${select('Trạng thái', 'status', [['', 'Tất cả trạng thái'], ...Object.entries(PRODUCT_STATUS)], st.status)}
        <button class="btn primary" data-act="new">+ Thêm sản phẩm</button></div>`);
      const has = re => m.categories.some(c => re.test(c.slug));
      mount($('#pd-hint', root), !has(/^dung-cu/) || !has(/^phu-kien/) ? html`<div class="notice warn" style="margin-bottom:16px"><strong>Chưa có danh mục Dụng cụ hoặc Phụ kiện.</strong> Tạo sẵn để thêm vợt, bóng, băng bảo vệ, túi…
        <button class="btn sm" data-act="seed-cats" style="margin-left:8px">Tạo nhanh danh mục</button> <a href="#/categories">Quản lý danh mục</a></div>` : '');
    }
    const fetchList = loadRegion(list, 'products', draw);
    const load = delay => fetchList(st, delay);
    function draw(data) {
      mount(list, html`${table([
        { h: 'Sản phẩm', cell: p => html`<div class="cellrow">${thumb(p.image, p.name)}<div><span class="name">${p.name}</span><span class="sub mono">${p.slug}</span></div></div>` },
        { h: 'Danh mục', cell: p => html`${p.category_name || '—'}<span class="sub">${p.brand_name || 'Không thương hiệu'} · ${TARGET_LABEL[p.target_group]}</span>` },
        { h: 'Giá bán', cls: 'num', cell: p => p.min_price == null ? '—' : p.min_price === p.max_price ? money(p.min_price) : html`${money(p.min_price)}<span class="sub">đến ${money(p.max_price)}</span>` },
        { h: 'Tồn', cls: 'num', cell: p => html`<strong>${num(p.stock)}</strong><span class="sub">${p.variant_count} biến thể</span>` },
        { h: 'Trạng thái', cell: p => productBadge(p.status) },
        { h: 'Cập nhật', cell: p => html`<span class="nowrap small muted">${dt(p.updated_at)}</span>` },
        { h: '', cls: 'num', cell: p => html`<div class="actions"><button class="btn sm" data-act="edit" data-id="${p.product_id}">Sửa</button><button class="btn sm ${p.status === 'ACTIVE' ? '' : 'primary'}" data-act="status" data-id="${p.product_id}" data-to="${p.status === 'ACTIVE' ? 'HIDDEN' : 'ACTIVE'}">${p.status === 'ACTIVE' ? 'Ẩn' : p.status === 'HIDDEN' ? 'Hiện lại' : 'Bán lại'}</button></div>` },
      ], data.rows, { empty: 'Chưa có sản phẩm phù hợp.', emptyHint: html`<p>Bấm “Thêm sản phẩm” hoặc đổi bộ lọc.</p>` })}${pager(data)}`);
    }

    // ── Biểu mẫu thêm/sửa ───────────────────────────────────────────────────
    let editSequence = 0;
    async function edit(id) {
      const my = ++editSequence;
      let d = null;
      try { if (id) d = await api.get('product', { id }); }
      catch (err) { if (my === editSequence && root.isConnected) throw err; return; }
      if (my !== editSequence || !root.isConnected) return;
      const p = d ? d.product : { status: 'ACTIVE', target_group: 'UNISEX', category_id: '', brand_id: '' };
      let variants = d ? d.variants.map(v => ({ ...v })) : [newVariant()];
      let images = d ? d.images.map(i => ({ id: i.image_id, url: i.image_url, alt: i.alt_text ?? null, primary: i.is_primary })) : [];
      if (!m.categories.length) return toast('Hãy tạo danh mục trước khi thêm sản phẩm.', 'bad');
      let uploading = false, saving = false;
      const imageBusy = () => uploading || saving;
      // Chỉ sửa modal này khi form vẫn còn mở và không bị thay bằng modal khác.
      const ownsDialog = form => form.parentElement === $('#dlg') && $('#dlg').open && root.isConnected && !api.accessLost;
      const syncImageControls = form => {
        if (!ownsDialog(form)) return;
        const busy = imageBusy();
        $$('[data-submit], #iup, #ifile, #iurl, #iadd, #imgs input, #imgs button', form).forEach(el => { el.disabled = busy; });
      };

      const varRow = v => {
        const ro = v.variant_id ? 'readonly title="Biến thể đã lưu: không đổi SKU, size, màu"' : '';
        return html`<tr><td><input data-f="sku" value="${v.sku}" maxlength="80" required ${raw(ro)} style="min-width:150px"></td>
          <td><input data-f="size" value="${v.size}" maxlength="30" placeholder="ONE_SIZE" ${raw(ro)} style="width:84px"></td>
          <td><input data-f="color" value="${v.color === 'DEFAULT' ? '' : v.color}" maxlength="50" placeholder="DEFAULT" ${raw(ro)} style="width:96px"></td>
          <td><input data-f="price" type="number" min="0" step="1" required value="${v.price}" style="width:112px" inputmode="numeric"></td>
          <td><input data-f="compare" type="number" min="0" step="1" value="${v.compare_at_price ?? ''}" style="width:112px" inputmode="numeric"></td>
          <td><input data-f="weight" type="number" min="0" step="1" value="${v.weight_grams}" style="width:84px" inputmode="numeric"></td>
          <td class="num">${v.variant_id ? html`<strong>${num(v.stock_quantity)}</strong>` : html`<input data-f="stock" type="number" min="0" step="1" value="${v.stock}" style="width:84px" aria-label="Tồn ban đầu">`}</td>
          <td><label class="sw" title="Đang bán"><input type="checkbox" data-f="active" ${raw(v.is_active ? 'checked' : '')} aria-label="Đang bán"><i></i></label></td>
          <td>${v.variant_id ? '' : html`<button type="button" class="btn sm ghost danger" data-vdel>Xóa</button>`}</td></tr>`;
      };
      const imgRow = (im, i) => html`<div class="img-row">${thumb(im.url)}<input data-f="url" value="${im.url}" maxlength="1000" aria-label="Đường dẫn ảnh ${i + 1}"><label class="check"><input type="radio" name="primary" data-f="primary" ${raw(im.primary ? 'checked' : '')}> Ảnh chính</label><button type="button" class="btn sm ghost danger" data-idel>Xóa</button></div>`;

      openDialog({
        title: id ? 'Sửa sản phẩm' : 'Thêm sản phẩm', size: 'lg', submit: 'Lưu sản phẩm',
        body: html`<div class="stack">
          <div class="grid2">${field('Tên sản phẩm', 'name', { value: p.name || '', required: true, attrs: 'maxlength="255"' })}
            ${field('Đường dẫn (slug)', 'slug', { value: p.slug || '', attrs: 'maxlength="150"', hint: 'Để trống để tự tạo từ tên. Đổi slug làm đổi địa chỉ trang sản phẩm.' })}</div>
          <div class="grid3">${select('Danh mục', 'categoryId', catOptions(m.categories, false), p.category_id)}
            ${select('Thương hiệu', 'brandId', [['', '— Không có —'], ...m.brands.map(b => [b.id, b.name])], p.brand_id ?? '')}
            ${select('Đối tượng', 'targetGroup', Object.entries(TARGET_LABEL), p.target_group)}</div>
          <div class="grid3">${select('Trạng thái', 'status', Object.entries(PRODUCT_STATUS), p.status, { hint: 'Ẩn hoặc ngừng kinh doanh: khách không thấy và không đặt được.' })}
            ${field('Môn thể thao', 'sportType', { value: p.sport_type || '', attrs: 'maxlength="100" placeholder="Cầu lông, bóng đá…"' })}
            ${field('Chất liệu', 'material', { value: p.material || '', attrs: 'maxlength="150"' })}</div>
          ${textarea('Mô tả', 'description', { value: p.description || '', attrs: 'maxlength="5000" rows="3"' })}
          <section><h3 style="margin-bottom:6px">Biến thể (size, màu, giá)</h3>
            <p class="muted small" style="margin-bottom:8px">Giá bán và tồn kho nằm ở từng biến thể. Sản phẩm không chia size: để trống Size và Màu. SKU, size và màu không thể đổi sau khi lưu. Để đổi quy cách, tắt “Đang bán” ở dòng cũ và thêm biến thể với SKU và cặp size/màu chưa dùng. Cập nhật tồn của dòng đã lưu ở mục “Hàng còn lại trong kho”.</p>
            <div class="tablewrap"><table class="var-table"><thead><tr><th>SKU</th><th>Size</th><th>Màu</th><th>Giá bán (đ)</th><th>Giá gốc (đ)</th><th>Nặng (g)</th><th class="num">Tồn</th><th>Bán</th><th></th></tr></thead><tbody id="vbody"></tbody></table></div>
            <button type="button" class="btn sm mt-s" id="vadd">+ Thêm biến thể</button></section>
          <section><h3 style="margin-bottom:6px">Ảnh sản phẩm</h3>
            <p class="muted small" style="margin-bottom:6px">JPG, PNG hoặc WebP, tối đa 5 MB mỗi ảnh. Ảnh tải lên được lưu trong thư mục images của website.</p>
            <div id="imgs"></div>
            <div class="filters mt-s" style="margin-bottom:0"><button type="button" class="btn sm" id="iup">Tải ảnh lên</button><input type="file" id="ifile" accept="image/jpeg,image/png,image/webp" multiple hidden>
              <label class="field grow"><span class="muted small">Hoặc dùng đường dẫn có sẵn</span><input id="iurl" placeholder="images/ten-anh.jpg hoặc https://…" maxlength="1000"></label><button type="button" class="btn sm" id="iadd">Thêm</button></div>
            <p id="image-upload-status" class="small muted mt-s" role="status" aria-live="polite" hidden></p></section></div>`,
        canSubmit: () => !imageBusy(),
        onOpen(form) {
          const vbody = $('#vbody', form), imgs = $('#imgs', form);
          const readV = () => $$('tr', vbody).map((tr, i) => { const g = f => tr.querySelector(`[data-f="${f}"]`); return { ...variants[i], sku: g('sku').value.trim(), size: g('size').value.trim(), color: g('color').value.trim(), price: g('price').value, compare_at_price: g('compare').value, weight_grams: g('weight').value, is_active: g('active').checked, stock: g('stock')?.value ?? 0 }; });
          const readI = () => $$('.img-row', imgs).map((r, i) => ({ ...images[i], url: r.querySelector('[data-f="url"]').value.trim(), primary: r.querySelector('[data-f="primary"]').checked }));
          const drawV = () => mount(vbody, html`${variants.map(varRow)}`);
          const drawI = () => mount(imgs, images.length ? html`${images.map(imgRow)}` : html`<p class="muted small">Chưa có ảnh. Cửa hàng sẽ dùng hình giữ chỗ.</p>`);
          drawV(); drawI();
          form._read = () => ({ variants: readV(), images: readI() });
          $('#vadd', form).addEventListener('click', () => { variants = readV(); variants.push(newVariant(variants.at(-1)?.price ?? '')); drawV(); vbody.lastElementChild.querySelector('input').focus(); });
          vbody.addEventListener('click', e => { const b = e.target.closest('[data-vdel]'); if (!b) return; variants = readV(); variants.splice([...vbody.children].indexOf(b.closest('tr')), 1); if (!variants.length) variants.push(newVariant()); drawV(); });
          imgs.addEventListener('click', e => { const b = e.target.closest('[data-idel]'); if (!b || imageBusy()) return; images = readI(); images.splice([...imgs.children].indexOf(b.closest('.img-row')), 1); drawI(); });
          imgs.addEventListener('change', e => { if (!imageBusy() && e.target.dataset.f === 'url') { images = readI(); drawI(); } });
          const addImg = url => {
            images = readI();
            if (images.length >= 12) { toast('Tối đa 12 ảnh.', 'bad'); return false; }
            images.push({ id: null, url, alt: null, primary: !images.length }); drawI(); syncImageControls(form);
            return true;
          };
          $('#iadd', form).addEventListener('click', () => { const i = $('#iurl', form); if (!imageBusy() && i.value.trim() && addImg(i.value.trim())) i.value = ''; });
          $('#iurl', form).addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); $('#iadd', form).click(); } });
          $('#iup', form).addEventListener('click', () => { if (!imageBusy()) $('#ifile', form).click(); });
          const showUploadStatus = (text, warning = false) => {
            if (!ownsDialog(form)) return;
            const status = $('#image-upload-status', form);
            status.className = warning ? 'notice warn small mt-s' : 'muted small mt-s';
            status.textContent = text; status.hidden = !text;
          };
          $('#ifile', form).addEventListener('change', async e => {
            const fileInput = e.target;
            if (!ownsDialog(form) || imageBusy()) return;
            const files = Array.from(fileInput.files || []);
            if (!files.length) return;
            // Không gửi upload vượt giới hạn ảnh vì những tệp dư sẽ không có dòng sản phẩm.
            if (readI().length + files.length > 12) {
              showUploadStatus('Tối đa 12 ảnh. Chọn ít ảnh hơn để tải lên.', true);
              fileInput.value = '';
              return;
            }
            uploading = true; syncImageControls(form);
            let succeeded = 0;
            const failed = [];
            try {
              for (let i = 0; i < files.length; i++) {
                if (!ownsDialog(form)) return;
                const f = files[i];
                showUploadStatus(`Đang tải ảnh ${i + 1}/${files.length}. Chờ tải xong trước khi lưu.`);
                try {
                  const result = await api.upload(f);
                  if (!ownsDialog(form)) return; // Modal đã đóng/đổi: không đưa ảnh vào sản phẩm khác.
                  if (!result?.url || !addImg(result.url)) throw new Error('Không nhận được đường dẫn ảnh.');
                  succeeded++;
                } catch (err) {
                  if (!ownsDialog(form)) return;
                  failed.push(`${f.name}: ${err.message || 'Tải ảnh thất bại.'}`);
                }
              }
              showUploadStatus(failed.length
                ? `Đã tải ${succeeded}/${files.length} ảnh. Ảnh lỗi: ${failed.join('; ')} Chọn lại ảnh lỗi hoặc tiếp tục lưu các ảnh đã tải thành công.`
                : `Đã tải ${succeeded}/${files.length} ảnh. Bây giờ có thể lưu sản phẩm.`, failed.length > 0);
            } finally {
              uploading = false; fileInput.value = ''; syncImageControls(form);
            }
          });
          if (!id) { // tự tạo slug từ tên khi thêm mới nếu chưa gõ slug
            let touched = false; form.elements.slug.addEventListener('input', () => { touched = true; });
            form.elements.name.addEventListener('input', () => { if (!touched) form.elements.slug.value = slugify(form.elements.name.value); });
          }
        },
        onSubmit: async (form, v) => {
          const { variants: vs, images: ims } = form._read();
          const payload = {
            id: id || undefined, name: v.name, slug: v.slug || null, categoryId: Number(v.categoryId), brandId: v.brandId ? Number(v.brandId) : null,
            description: v.description || null, material: v.material || null, sportType: v.sportType || null, targetGroup: v.targetGroup, status: v.status,
            variants: vs.map(x => ({ id: x.variant_id || undefined, sku: x.sku, size: x.size || null, color: x.color || null, price: x.price === '' ? null : Number(x.price), compareAtPrice: x.compare_at_price === '' || x.compare_at_price == null ? null : Number(x.compare_at_price), weightGrams: Number(x.weight_grams) || 0, isActive: x.is_active, stock: x.variant_id ? undefined : Number(x.stock) || 0 })),
            images: ims.filter(i => i.url).map(i => ({ id: i.id || undefined, url: i.url, alt: i.alt || null, primary: i.primary })),
          };
          // Không bắt đầu upload mới trong lúc payload đang được lưu.
          saving = true; syncImageControls(form);
          try {
            await api.post('product_save', payload);
            toast(id ? 'Đã lưu sản phẩm' : 'Đã thêm sản phẩm');
            await load(); refreshBadges();
          } finally {
            saving = false; syncImageControls(form);
          }
        },
      });
    }

    root.addEventListener('click', async e => {
      const pg = e.target.closest('[data-page]'); if (pg) { st.page = Number(pg.dataset.page); return load(); }
      const b = e.target.closest('[data-act]'); if (!b) return;
      b.disabled = true;
      try {
        if (b.dataset.act === 'new') await edit(null);
        else if (b.dataset.act === 'edit') await edit(Number(b.dataset.id));
        else if (b.dataset.act === 'status') { await api.post('product_status', { id: Number(b.dataset.id), status: b.dataset.to }); toast(b.dataset.to === 'ACTIVE' ? 'Sản phẩm đang được bán' : 'Đã ẩn sản phẩm'); await load(); }
        else if (b.dataset.act === 'seed-cats') {
          for (const [name, slug] of [['Dụng cụ thể thao', 'dung-cu-the-thao'], ['Phụ kiện thể thao', 'phu-kien-the-thao']]) if (!m.categories.some(c => c.slug === slug)) await api.post('category_save', { name, slug, isActive: true });
          resetMeta(); m = await meta(true); filters(); toast('Đã tạo danh mục Dụng cụ và Phụ kiện');
        }
      } catch (err) { toast(err.message, 'bad'); } finally { b.disabled = false; }
    });
    root.addEventListener('dblclick', e => { const tr = e.target.closest('tr'); const btn = tr?.querySelector('[data-act="edit"]'); if (btn) btn.click(); });
    const reload = () => { st.page = 1; load(300); };
    root.addEventListener('input', e => { if (e.target.name === 'q' && e.target.closest('.filters')) { st.q = e.target.value.trim(); reload(); } });
    root.addEventListener('change', e => { const n = e.target.name; if (e.target.closest('.filters') && ['category', 'brand', 'status'].includes(n)) { st[n] = e.target.value; st.page = 1; load(); } });
    filters(); await load();
  },
};
