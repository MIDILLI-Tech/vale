/**
 * Page picker dialog.
 *
 * Phase 1 mechanical split from resources/js/editor.js (behavior-preserving).
 */
import { bp, getCsrfToken } from '../utils.js';
import { createModal } from './modal.js';

function openPagePicker(editor, currentSlug, onSelect, title = tjs('Select page')) {
  const m = createModal({ className: 'vl-modal-sm p-5', zIndex: 9999 });
  const modal = m.modal;
  modal.innerHTML = `
    <h3 class="vl-editor-modal-title mb-3"></h3>
    <input type="search" placeholder="${tjs('Search...')}" autofocus class="vl-input w-full mb-2">
    <div class="vl-editor-modal-results max-h-56"></div>
    <div class="vl-modal-actions-right mt-3">
      <button type="button" class="vl-btn vl-btn-secondary vl-picker-cancel">${tjs('Cancel')}</button>
      <button type="button" class="vl-btn vl-btn-secondary vl-picker-clear">${tjs('Current page')}</button>
    </div>`;
  modal.querySelector('.vl-editor-modal-title').textContent = title;

  const searchInput = modal.querySelector('input');
  const results = modal.querySelector('.vl-editor-modal-results');
  // Unfiltered list for client-side search; `visiblePages` is the current view.
  let allPages = [];
  let visiblePages = [];
  let pickerPage = 1;
  let requestSeq = 0;
  const PICKER_PER_PAGE = 20;

  function renderPickerItems(items) {
    results.innerHTML = '';
    if (!items.length) { results.innerHTML = `<p class="p-2.5 text-xs text-gray-400 text-center">${tjs('No pages found.')}</p>`; return; }
    items.forEach(item => {
      const row = document.createElement('button');
      row.type = 'button';
      row.className = 'vl-editor-modal-item border-0! rounded-none! border-b border-gray-100 dark:border-gray-800 text-left text-xs';
      row.textContent = item.title;

      const isSelected = item.slug === currentSlug;
      if (isSelected) {
        row.classList.add('is-selected');
        row.style.backgroundColor = 'rgba(99, 102, 241, 0.2)';
      }

      row.addEventListener('click', () => { onSelect(item.slug); m.close(); });
      results.appendChild(row);
    });
  }

  function renderPickerPager() {
    const old = results.parentNode.querySelector('.vl-picker-pager');
    if (old) old.remove();
    const totalItems = visiblePages.length;
    const totalPages = Math.ceil(totalItems / PICKER_PER_PAGE) || 1;
    if (totalItems <= PICKER_PER_PAGE && totalItems > 0) return;
    const pager = document.createElement('div');
    pager.className = 'vl-picker-pager';
    pager.style.cssText = 'display:flex;align-items:center;justify-content:space-between;padding:6px 2px;font-size:12px;color:#6b7280;border-top:1px solid #e5e7eb';
    const info = document.createElement('span');
    info.textContent = totalItems > 0 ? `Page ${pickerPage} of ${totalPages}` : '';
    const btnWrap = document.createElement('div');
    btnWrap.style.cssText = 'display:flex;gap:4px';
    const prev = document.createElement('button');
    prev.type = 'button'; prev.textContent = '←'; prev.title = tjs('Previous page');
    prev.className = 'vl-btn vl-btn-xs vl-btn-secondary';
    prev.style.padding = '2px 8px'; prev.style.fontSize = '12px';
    prev.disabled = pickerPage <= 1;
    prev.addEventListener('click', () => { if (pickerPage > 1) { pickerPage--; applyPickerPagination(); } });
    const next = document.createElement('button');
    next.type = 'button'; next.textContent = '→'; next.title = tjs('Next page');
    next.className = 'vl-btn vl-btn-xs vl-btn-secondary';
    next.style.padding = '2px 8px'; next.style.fontSize = '12px';
    next.disabled = pickerPage >= totalPages;
    next.addEventListener('click', () => { if (pickerPage < totalPages) { pickerPage++; applyPickerPagination(); } });
    btnWrap.appendChild(prev);
    btnWrap.appendChild(next);
    pager.appendChild(info);
    pager.appendChild(btnWrap);
    results.parentNode.insertBefore(pager, results.nextSibling);
  }

  function applyPickerPagination() {
    const start = (pickerPage - 1) * PICKER_PER_PAGE;
    renderPickerItems(visiblePages.slice(start, start + PICKER_PER_PAGE));
    renderPickerPager();
  }

  function showPages(items) {
    visiblePages = items;
    pickerPage = 1;
    applyPickerPagination();
  }

  /** Serves the query from the loaded list; false when the server has to be asked. */
  function showLocalMatches(q) {
    if (!allPages.length) return false;
    const lq = q.toLowerCase();
    const matches = q ? allPages.filter(item => item.title && item.title.toLowerCase().includes(lq)) : allPages;
    if (!matches.length) return false;
    requestSeq++; // a response still on its way belongs to an older query
    showPages(matches);
    return true;
  }

  function loadPages(q) {
    if (showLocalMatches(q)) return;
    const seq = ++requestSeq;
    results.innerHTML = `<p class="p-2.5 text-xs text-gray-400 text-center">${tjs('Searching…')}</p>`;
    const url = bp('/admin/posts/list-json?type=page&per_page=' + (window.VL_CLIENT_SEARCH_FETCH_LIMIT || 200) + (q ? '&q=' + encodeURIComponent(q) : ''));
    fetch(url, { headers: { 'X-CSRF-Token': getCsrfToken() } })
      .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
      .then(data => {
        if (seq !== requestSeq) return;
        const items = Array.isArray(data) ? data : (data.items || []);
        if (!q) allPages = items;
        showPages(items);
      })
      .catch(() => {
        if (seq !== requestSeq) return;
        results.innerHTML = `<p class="p-2.5 text-xs text-red-500 text-center">${tjs('Error loading pages.')}</p>`;
      });
  }

  loadPages('');

  let searchTimer = null;
  searchInput.addEventListener('input', () => {
    clearTimeout(searchTimer);
    const q = searchInput.value;
    if (showLocalMatches(q)) return;
    searchTimer = setTimeout(() => loadPages(q), 200);
  });

  modal.querySelector('.vl-picker-cancel').addEventListener('click', () => m.close());
  modal.querySelector('.vl-picker-clear').addEventListener('click', () => { onSelect(''); m.close(); });

  setTimeout(() => searchInput.focus(), 50);
}

export { openPagePicker };
