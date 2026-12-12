// 쓰담마을 공통 스크립트
// 화면에 글을 넣을 때는 항상 textContent 를 쓴다 (innerHTML 금지: XSS 방지).
'use strict';

const SD = {
  csrf: null,

  /** API 호출. 실패해도 예외 없이 {ok:false, error} 를 돌려준다. */
  async api(url, { method, body } = {}) {
    const opts = { method: method || (body !== undefined ? 'POST' : 'GET'), headers: { Accept: 'application/json' }, credentials: 'same-origin' };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    if (SD.csrf && opts.method !== 'GET') opts.headers['X-CSRF-Token'] = SD.csrf;
    try {
      const res = await fetch(url, opts);
      const data = await res.json().catch(() => null);
      if (data && typeof data === 'object') return Object.assign({ status: res.status }, data);
      return { ok: false, status: res.status, error: '서버 응답을 읽을 수 없어요. 잠시 후 다시 시도해 주세요.' };
    } catch (e) {
      return { ok: false, status: 0, error: '서버에 연결할 수 없어요. 인터넷 연결을 확인해 주세요.' };
    }
  },

  /** 요소 만들기: SD.el('p', {className:'x', text:'...'}, child...) */
  el(tag, props = {}, ...children) {
    const node = document.createElement(tag);
    for (const [k, v] of Object.entries(props)) {
      if (v === undefined || v === null || v === false) continue;
      if (k === 'text') node.textContent = v;
      else if (k === 'className') node.className = v;
      else if (k === 'dataset') Object.assign(node.dataset, v);
      else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
      else node.setAttribute(k, v === true ? '' : v);
    }
    for (const c of children.flat()) {
      if (c === null || c === undefined || c === false) continue;
      node.append(c instanceof Node ? c : document.createTextNode(String(c)));
    }
    return node;
  },

  won(n) { return Number(n).toLocaleString('ko-KR') + '원'; },

  /** 'YYYY-MM-DD' → '12월 20일 (금)' */
  date(s) {
    const [y, m, d] = String(s).slice(0, 10).split('-').map(Number);
    const dt = new Date(y, m - 1, d);
    return `${m}월 ${d}일 (${'일월화수목금토'[dt.getDay()]})`;
  },

  dateTime(s) {
    const dt = new Date(s);
    if (isNaN(dt)) return '';
    return dt.toLocaleString('ko-KR', { month: 'long', day: 'numeric', hour: '2-digit', minute: '2-digit' });
  },

  /** 안내 상자에 문구 쓰기. type: ok | error | warm | '' */
  say(box, text, type = '') {
    box.textContent = text || '';
    box.className = 'notice' + (type ? ' ' + type : '');
    box.setAttribute('role', type === 'error' ? 'alert' : 'status');
  },

  /** 오류 응답의 field 에 맞는 입력칸을 표시하고 커서를 옮긴다 */
  markField(form, field) {
    form.querySelectorAll('[aria-invalid]').forEach(i => i.removeAttribute('aria-invalid'));
    if (!field) return;
    const input = form.elements[field];
    if (input && input.setAttribute) { input.setAttribute('aria-invalid', 'true'); input.focus(); }
  },

  busy(button, on, label) {
    if (on) { button.dataset.label = button.textContent; button.textContent = label || '처리 중…'; button.disabled = true; }
    else { button.textContent = button.dataset.label || button.textContent; button.disabled = false; }
  },

  /** 글자 수 표시 */
  counter(input, out) {
    const max = Number(input.getAttribute('maxlength'));
    const update = () => { out.textContent = `${input.value.length} / ${max}`; };
    input.addEventListener('input', update); update();
  },

  /** 오늘 날짜 'YYYY-MM-DD' (기기 시간 기준) */
  today() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  },

  addDays(s, n) {
    const [y, m, d] = s.split('-').map(Number);
    const dt = new Date(y, m - 1, d + n);
    return `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;
  },
};
