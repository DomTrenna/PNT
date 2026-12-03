/* Controle de Ponto — JavaScript vanilla.
 * Nada aqui é fonte de verdade: o horário, a sequência e os cálculos são decididos pelo servidor. */
(() => {
  'use strict';

  const body = document.body;
  const page = body.dataset.page || '';
  const tz = body.dataset.tz || 'America/Sao_Paulo';
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  let offsetMs = Number(body.dataset.serverNow || 0) * 1000 - Date.now(); // relógio do servidor − relógio local

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const pad = (n) => String(n).padStart(2, '0');
  const fmtMin = (m) => `${pad(Math.floor(m / 60))}:${pad(m % 60)}`;
  const serverNow = () => new Date(Date.now() + offsetMs);
  const fmtTime = new Intl.DateTimeFormat('pt-BR', { timeZone: tz, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
  const fmtDate = new Intl.DateTimeFormat('pt-BR', { timeZone: tz, weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' });

  /* ---------- avisos ---------- */
  function toast(message, kind) {
    const box = $('#toasts');
    if (!box) return;
    const el = document.createElement('div');
    el.className = `toast toast-${kind === 'ok' ? 'ok' : 'err'}`;
    el.textContent = message;
    box.appendChild(el);
    setTimeout(() => el.remove(), 5000);
  }

  async function api(url, options = {}) {
    const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json', ...(options.headers || {}) }, ...options });
    let data = null;
    try { data = await res.json(); } catch (_) { /* resposta não-JSON */ }
    return { res, data };
  }

  /* ---------- formulários de nickname (validação de conveniência; o servidor revalida) ---------- */
  const NICK_RE = /^[\p{L}\p{N}][\p{L}\p{N}_.-]*$/u;
  $$('form[data-nick-form]').forEach((form) => {
    const input = $('#nickname', form);
    const check = () => {
      const v = input.value.trim();
      let msg = '';
      if (v.length < 3 || v.length > 20) msg = 'Use entre 3 e 20 caracteres.';
      else if (!NICK_RE.test(v)) msg = 'Use apenas letras, números, ponto, hífen e sublinhado (sem espaços).';
      input.setCustomValidity(msg);
      return msg === '';
    };
    input.addEventListener('input', () => { input.classList.add('touched'); check(); });
    form.addEventListener('submit', (ev) => {
      if (!check()) { ev.preventDefault(); input.classList.add('touched'); input.reportValidity(); }
    });
  });

  /* ---------- copiar código de recuperação ---------- */
  $$('[data-copy]').forEach((btn) => btn.addEventListener('click', async () => {
    const target = $(btn.dataset.copy);
    if (!target) return;
    try { await navigator.clipboard.writeText(target.textContent.trim()); toast('Código copiado.', 'ok'); }
    catch (_) {
      const r = document.createRange(); r.selectNodeContents(target);
      const s = getSelection(); s.removeAllRanges(); s.addRange(r);
      toast('Selecione e copie o código manualmente.', 'err');
    }
  }));

  /* ---------- relógio (hora do servidor) ---------- */
  const clockEl = $('#clock');
  const dateEl = $('#today-date');
  function tickClock() {
    const now = serverNow();
    if (clockEl) clockEl.textContent = fmtTime.format(now);
    if (dateEl) dateEl.textContent = fmtDate.format(now);
  }

  /* ---------- dashboard ---------- */
  if (page === 'dashboard') {
    const root = $('#dashboard');
    const btn = $('#mark-btn');
    const btnText = $('#mark-btn-text');
    const endpoints = JSON.parse(btn.dataset.endpoints);
    const statusLabels = { none: 'Nenhuma marcação hoje', in_progress: 'Jornada em andamento', complete: 'Jornada concluída', incomplete: 'Jornada incompleta' };
    let state = JSON.parse(root.dataset.state);

    function renderTotals() {
      let worked = state.worked_min;
      let brk = state.break_min;
      const live = $('#live-flag');
      if (state.running) {
        const elapsed = Math.max(0, Math.floor((serverNow().getTime() / 1000 - state.running.since) / 60));
        if (state.running.kind === 'work') worked += elapsed; else brk += elapsed;
        live.hidden = state.running.kind !== 'work';
      } else {
        live.hidden = true;
      }
      $('#total-worked').textContent = fmtMin(worked);
      $('#total-break').textContent = fmtMin(brk);
    }

    function render(s) {
      state = s;
      offsetMs = s.server_now * 1000 - Date.now();
      $$('[data-mark]').forEach((card) => {
        const step = card.dataset.mark;
        const t = s.marks[step];
        $('.mark-time', card).textContent = t || '--:--';
        $('.chip', card).textContent = t ? 'Registrado' : 'Pendente';
        card.classList.toggle('is-done', !!t);
        card.classList.toggle('is-next', s.next === step);
      });
      const badge = $('#day-status');
      badge.className = `badge badge-${s.status}`;
      badge.textContent = statusLabels[s.status] || '';
      btn.disabled = !s.next;
      btnText.textContent = s.next ? `Registrar ${s.next_label}` : (s.status === 'complete' ? 'Jornada de hoje concluída' : 'Jornada incompleta');
      renderTotals();
    }

    btn.addEventListener('click', async () => {
      if (!state.next) return;
      if (!confirm(`Registrar "${state.next_label}" agora?\nO registro usa o horário do servidor e não poderá ser alterado.`)) return;
      btn.disabled = true;
      try {
        const { res, data } = await api(endpoints[state.next], {
          method: 'POST',
          headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/json' },
          body: '{}',
        });
        if (res.status === 401) { location.href = 'index.php'; return; }
        if (data && data.state) render(data.state); else render(state);
        if (res.ok && data && data.ok) toast(data.message, 'ok');
        else toast((data && data.error) || 'Não foi possível registrar. Tente novamente.', 'err');
      } catch (_) {
        render(state);
        toast('Sem conexão com o servidor. Tente novamente.', 'err');
      }
    });

    async function refresh() {
      try {
        const { res, data } = await api('api/state.php');
        if (res.status === 401) { location.href = 'index.php'; return; }
        if (data && data.ok) render(data.state);
      } catch (_) { /* mantém o estado atual */ }
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    setInterval(refresh, 300000);

    render(state);
    setInterval(() => { tickClock(); renderTotals(); }, 1000);
  } else {
    tickClock();
    setInterval(tickClock, 1000);
  }

  /* ---------- histórico ---------- */
  if (page === 'history') {
    const form = $('#filter-form');
    const fromEl = $('#from');
    const toEl = $('#to');
    const errEl = $('#filter-error');
    const body_ = $('#history-body');
    const statusText = { complete: 'Concluída', in_progress: 'Em andamento', incomplete: 'Incompleta' };
    let ranges = null;

    const setNote = (id, t) => {
      const parts = [];
      if (t.complete_days) parts.push(`${t.complete_days} dia(s) concluído(s)`);
      if (t.incomplete_days) parts.push(`${t.incomplete_days} incompleto(s) fora da soma`);
      $(id).textContent = parts.join(' · ');
    };

    function cell(tr, label, text) {
      const td = document.createElement('td');
      td.dataset.label = label;
      td.textContent = text;
      tr.appendChild(td);
      return td;
    }

    function renderHistory(d) {
      ranges = d.ranges;
      fromEl.value = d.from;
      toEl.value = d.to;
      for (const k of ['today', 'week', 'month', 'period']) {
        $(`#sum-${k}`).textContent = d.totals[k].total;
        setNote(`#sum-${k}-note`, d.totals[k]);
      }
      body_.replaceChildren();
      if (!d.days.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 8; td.className = 'muted center'; td.textContent = 'Nenhum registro neste período.';
        tr.appendChild(td); body_.appendChild(tr);
        return;
      }
      for (const day of d.days) {
        const tr = document.createElement('tr');
        cell(tr, 'Data', `${day.date_label} (${day.weekday})`);
        cell(tr, 'Entrada', day.marks.entry || '—');
        cell(tr, 'Saída almoço', day.marks.lunch_start || '—');
        cell(tr, 'Retorno', day.marks.lunch_end || '—');
        cell(tr, 'Saída', day.marks.exit || '—');
        cell(tr, 'Intervalo', day.break || '—');
        cell(tr, 'Trabalhado', day.worked || '—');
        const st = cell(tr, 'Status', '');
        const badge = document.createElement('span');
        badge.className = `badge badge-${day.status}`;
        badge.textContent = statusText[day.status] || day.status;
        st.appendChild(badge);
        body_.appendChild(tr);
      }
    }

    async function load(from, to) {
      errEl.hidden = true;
      const q = new URLSearchParams();
      if (from) q.set('from', from);
      if (to) q.set('to', to);
      try {
        const { res, data } = await api(`api/history.php?${q}`);
        if (res.status === 401) { location.href = 'index.php'; return; }
        if (!res.ok || !data || !data.ok) {
          errEl.textContent = (data && data.error) || 'Não foi possível carregar o histórico.';
          errEl.hidden = false;
          return;
        }
        renderHistory(data);
      } catch (_) {
        errEl.textContent = 'Sem conexão com o servidor.';
        errEl.hidden = false;
      }
    }

    form.addEventListener('submit', (ev) => { ev.preventDefault(); load(fromEl.value, toEl.value); });
    $$('[data-range]').forEach((b) => b.addEventListener('click', () => {
      if (!ranges) return;
      const start = { today: ranges.today, week: ranges.week_start, month: ranges.month_start }[b.dataset.range];
      load(start, ranges.today);
    }));
    load('', '');
  }
})();
