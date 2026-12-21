// Chức năng 12 — Danh mục (có cấp cha/con) và thương hiệu.
import { api, html, raw, mount, $, openDialog, confirmBox, toast, num, table, tabs, field, select, catOptions, resetMeta, badge, slugify } from '../../shared/core.js';

export default {
  async render({ root }) {
    const st = { tab: 'categories' };
    let cats = [], brands = [], sequence = 0, ready = false, loadError = '';
    const deleting = new Set();
    mount(root, html`<div id="ct-tabs"></div><div class="panel" id="ct-body"></div>`);

    async function load() {
      const ticket = ++sequence;
      try {
        const rows = await Promise.all([api.get('categories'), api.get('brands')]);
        if (ticket !== sequence || !root.isConnected) return;
        [cats, brands] = rows.map(x => x.rows);
        ready = true;
        loadError = '';
      } catch (err) {
        if (ticket !== sequence || !root.isConnected) return;
        loadError = err.message || 'Không tải được dữ liệu.';
      }
      draw();
    }
    function draw() {
      mount($('#ct-tabs', root), tabs([{ v: 'categories', label: 'Danh mục', count: cats.length }, { v: 'brands', label: 'Thương hiệu', count: brands.length }], st.tab));
      const body = $('#ct-body', root);
      const warning = loadError ? html`<div class="notice bad" role="alert">Không tải được danh mục và thương hiệu: ${loadError} <button type="button" class="btn sm" data-act="retry">Thử lại</button></div>` : '';
      if (!ready) { mount(body, warning); return; }
      if (st.tab === 'categories') {
        mount(body, html`${warning}<div class="panel-head"><h2>Danh mục sản phẩm</h2><button class="btn primary right" data-act="cat-new">+ Thêm danh mục</button>
          <p>Danh mục đang ẩn sẽ làm sản phẩm bên trong không hiển thị ở cửa hàng. Danh mục chỉ xóa được khi không còn sản phẩm và danh mục con.</p></div>
          <div class="notice" style="margin-bottom:14px">Danh mục đang hiển thị sẽ tự động xuất hiện trong bộ lọc và liên kết tại cửa hàng (danh mục mới dùng đường dẫn <span class="mono">products.html?category=&lt;slug&gt;</span>).</div>
          ${table([
            { h: 'Danh mục', cell: c => html`<span class="name" style="padding-left:${c.parent_id ? 22 : 0}px">${c.parent_id ? '↳ ' : ''}${c.name}</span><span class="sub mono" style="padding-left:${c.parent_id ? 22 : 0}px">${c.slug}</span>` },
            { h: 'Sản phẩm', cls: 'num', cell: c => num(c.product_count) },
            { h: 'Danh mục con', cls: 'num', cell: c => num(c.child_count) },
            { h: 'Hiển thị', cell: c => c.is_active ? badge('ok', 'Đang hiển thị') : badge('warn', 'Đang ẩn') },
            { h: '', cls: 'num', cell: c => html`<div class="actions"><button class="btn sm" data-act="cat-edit" data-id="${c.category_id}">Sửa</button><button class="btn sm danger" data-act="cat-del" data-id="${c.category_id}" ${raw(c.product_count || c.child_count ? 'disabled title="Còn sản phẩm hoặc danh mục con"' : deleting.has('cat-del:' + c.category_id) ? 'disabled' : '')}>Xóa</button></div>` },
          ], cats, { empty: 'Chưa có danh mục.' })}`);
      } else {
        mount(body, html`${warning}<div class="panel-head"><h2>Thương hiệu</h2><button class="btn primary right" data-act="brand-new">+ Thêm thương hiệu</button></div>
          ${table([
            { h: 'Thương hiệu', cell: b => html`<span class="name">${b.name}</span><span class="sub mono">${b.slug}</span>` },
            { h: 'Sản phẩm', cls: 'num', cell: b => num(b.product_count) },
            { h: 'Hiển thị', cell: b => b.is_active ? badge('ok', 'Đang dùng') : badge('warn', 'Tạm ẩn') },
            { h: '', cls: 'num', cell: b => html`<div class="actions"><button class="btn sm" data-act="brand-edit" data-id="${b.brand_id}">Sửa</button><button class="btn sm danger" data-act="brand-del" data-id="${b.brand_id}" ${raw(b.product_count ? 'disabled title="Còn sản phẩm"' : deleting.has('brand-del:' + b.brand_id) ? 'disabled' : '')}>Xóa</button></div>` },
          ], brands, { empty: 'Chưa có thương hiệu.' })}`);
      }
    }

    function catForm(c) {
      const opts = catOptions(cats.filter(x => x.category_id !== c?.category_id).map(x => ({ id: x.category_id, name: x.name, parentId: x.parent_id, isActive: x.is_active })), false);
      openDialog({
        title: c ? 'Sửa danh mục' : 'Thêm danh mục', size: 'sm',
        body: html`<div class="stack">${field('Tên danh mục', 'name', { value: c?.name || '', required: true, attrs: 'maxlength="100" placeholder="Ví dụ: Dụng cụ thể thao"' })}
          ${field('Đường dẫn (slug)', 'slug', { value: c?.slug || '', attrs: 'maxlength="150"', hint: 'Để trống để tự tạo từ tên.' })}
          ${select('Danh mục cha', 'parentId', [['', '— Danh mục gốc —'], ...opts], c?.parent_id ?? '')}
          <label class="check"><input type="checkbox" name="isActive" value="1" ${raw(c?.is_active === false ? '' : 'checked')}> Hiển thị ở cửa hàng</label></div>`,
        onOpen(form) { if (!c) { let t = false; form.elements.slug.addEventListener('input', () => { t = true; }); form.elements.name.addEventListener('input', () => { if (!t) form.elements.slug.value = slugify(form.elements.name.value); }); } },
        onSubmit: async (f, v) => { await api.post('category_save', { id: c?.category_id, name: v.name, slug: v.slug || null, parentId: v.parentId ? Number(v.parentId) : null, isActive: !!v.isActive }); resetMeta(); toast('Đã lưu danh mục'); await load(); },
      });
    }
    function brandForm(b) {
      openDialog({
        title: b ? 'Sửa thương hiệu' : 'Thêm thương hiệu', size: 'sm',
        body: html`<div class="stack">${field('Tên thương hiệu', 'name', { value: b?.name || '', required: true, attrs: 'maxlength="100"' })}
          ${field('Đường dẫn (slug)', 'slug', { value: b?.slug || '', attrs: 'maxlength="150"', hint: 'Để trống để tự tạo từ tên.' })}
          ${field('Logo (đường dẫn ảnh)', 'logoUrl', { value: b?.logo_url || '', attrs: 'maxlength="1000" placeholder="images/logo.png"', hint: 'Không bắt buộc.' })}
          <label class="check"><input type="checkbox" name="isActive" value="1" ${raw(b?.is_active === false ? '' : 'checked')}> Đang sử dụng</label></div>`,
        onSubmit: async (f, v) => { await api.post('brand_save', { id: b?.brand_id, name: v.name, slug: v.slug || null, logoUrl: v.logoUrl || null, isActive: !!v.isActive }); resetMeta(); toast('Đã lưu thương hiệu'); await load(); },
      });
    }

    root.addEventListener('click', async e => {
      const t = e.target.closest('.tab'); if (t) { st.tab = t.dataset.tab; return draw(); }
      const b = e.target.closest('[data-act]'); if (!b || b.disabled) return;
      const id = Number(b.dataset.id), a = b.dataset.act;
      try {
        if (a === 'retry') await load();
        else if (a === 'cat-new') catForm(null);
        else if (a === 'cat-edit') catForm(cats.find(c => c.category_id === id));
        else if (a === 'brand-new') brandForm(null);
        else if (a === 'brand-edit') brandForm(brands.find(x => x.brand_id === id));
        else if (a === 'cat-del' || a === 'brand-del') {
          const isCat = a === 'cat-del', row = isCat ? cats.find(c => c.category_id === id) : brands.find(x => x.brand_id === id);
          const token = a + ':' + id;
          if (!row || deleting.has(token)) return;
          deleting.add(token); b.disabled = true;
          try {
            if (!await confirmBox({ title: 'Xóa ' + (isCat ? 'danh mục' : 'thương hiệu') + '?', message: `“${row.name}” sẽ bị xóa vĩnh viễn. Không thể hoàn tác.`, ok: 'Xóa', danger: true }) || !root.isConnected) return;
            await api.post(isCat ? 'category_delete' : 'brand_delete', { id });
            if (isCat) cats = cats.filter(c => c.category_id !== id);
            else brands = brands.filter(b => b.brand_id !== id);
            resetMeta(); toast('Đã xóa'); await load();
          } finally {
            deleting.delete(token);
            const current = $(`[data-act="${a}"][data-id="${id}"]`, root);
            const latest = isCat ? cats.find(c => c.category_id === id) : brands.find(b => b.brand_id === id);
            if (current && latest) current.disabled = !!(latest.product_count || (isCat && latest.child_count));
          }
        }
      } catch (err) { toast(err.message, 'bad'); }
    });
    await load();
  },
};
