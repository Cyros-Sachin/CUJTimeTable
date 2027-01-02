// The exam picker at the top of the page. The chosen exam is remembered, so every page opens on it.

import { el } from './ui.js';

const KEY = 'examCycle';

function remembered() {
  try { return Number(localStorage.getItem(KEY)) || null; } catch { return null; }
}

export function rememberCycle(id) {
  try { localStorage.setItem(KEY, String(id)); } catch { /* not remembered */ }
}

/** The exam in the address, else the remembered one, else the newest. null when there are none. */
export function startCycle(cycles) {
  const fromUrl = Number(new URLSearchParams(location.search).get('cycle_id')) || null;
  const found = [fromUrl, remembered()].find((id) => id && cycles.some((c) => c.id === id));
  return found || (cycles[0] ? cycles[0].id : null);
}

/** Fill the picker and return the exam to start with. onChange(id) runs when another exam is picked. */
export function setupCyclePicker(cycles, onChange) {
  const select = document.getElementById('cycleSelect');
  const id = startCycle(cycles);
  select.innerHTML = '';
  cycles.forEach((c) => select.appendChild(el('option', { value: String(c.id) },
    `${c.title}, ${c.month_year}${c.status === 'LOCKED' || c.can_edit === false ? ' (locked)' : ''}`)));
  if (!cycles.length) select.appendChild(el('option', { value: '' }, 'No exams yet'));
  select.disabled = !cycles.length;
  if (id) select.value = String(id);
  select.addEventListener('change', () => {
    const next = Number(select.value);
    rememberCycle(next);
    onChange(next);
  });
  return id;
}
