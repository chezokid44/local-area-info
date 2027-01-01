// Small helpers shared by the news, events and business pages.
import { el } from './site.js';

export const $ = (id) => document.getElementById(id);
export const query = new URLSearchParams(location.search);
export const villages = { both: 'Both villages', cheslyn_hay: 'Cheslyn Hay', great_wyrley: 'Great Wyrley' };

// Event times are stored as UK clock time. Reading and writing them as UTC keeps them exactly as typed.
const local = (text) => new Date(text.replace(' ', 'T') + 'Z');
const show = (date, options) => date.toLocaleString('en-GB', { timeZone: 'UTC', ...options });
export const eventDate = (text, options = { weekday: 'short', day: 'numeric', month: 'long' }) => show(local(text), options);
export const eventTime = (text) => show(local(text), { hour: 'numeric', minute: '2-digit', hour12: true }).replace(':00', '').replace(' ', '');
export const eventWhen = (event) => event.starts_at.slice(0, 10) === event.ends_at.slice(0, 10)
  ? `${eventDate(event.starts_at)}, ${eventTime(event.starts_at)} to ${eventTime(event.ends_at)}`
  : `${eventDate(event.starts_at)}, ${eventTime(event.starts_at)} to ${eventDate(event.ends_at)}, ${eventTime(event.ends_at)}`;

/** A moment stored in UTC, shown as a UK date. */
export const postedOn = (utc) => new Date(utc.replace(' ', 'T') + 'Z').toLocaleDateString('en-GB', { timeZone: 'Europe/London', day: 'numeric', month: 'long', year: 'numeric' });

/** Plain text as paragraphs, with web addresses made into links. */
export function paragraphs(text) {
  return text.split(/\n\s*\n/).filter((part) => part.trim()).map((part) => {
    const p = el('p', { className: 'written' });
    part.trim().split(/(https?:\/\/[^\s<>"]+[^\s<>".,;:!?)])/).forEach((piece, i) => {
      p.append(i % 2 ? el('a', { href: piece, rel: 'nofollow noopener' }, piece) : piece);
    });
    return p;
  });
}

export const statusTag = (status) => status === 'approved' ? null
  : el('span', { className: 'tag quiet' }, status === 'pending' ? 'Waiting for approval' : 'Turned down');

export const empty = (title, text, ...more) => el('div', { className: 'empty' }, el('h3', {}, title), el('p', {}, text), ...more);

export function fillSelect(select, options, first) {
  select.replaceChildren(...(first === undefined ? [] : [el('option', { value: '' }, first)]),
    ...options.map((option) => Array.isArray(option) ? el('option', { value: option[0] }, option[1]) : el('option', { value: option }, option)));
}

/** Previous and next buttons. `go` is called with the page to show. */
export function pager(data, go) {
  if (data.pages <= 1) return [];
  return [
    el('button', { type: 'button', className: 'plain small', disabled: data.page <= 1, onclick: () => go(data.page - 1) }, 'Previous'),
    el('span', {}, `Page ${data.page} of ${data.pages}`),
    el('button', { type: 'button', className: 'plain small', disabled: data.page >= data.pages, onclick: () => go(data.page + 1) }, 'Next'),
  ];
}

/** A delete button that asks once more before it does anything. */
export function deleteButton(label, action) {
  const button = el('button', { type: 'button', className: 'plain' }, label);
  button.addEventListener('click', () => {
    if (button.dataset.sure) return action();
    button.dataset.sure = '1';
    button.textContent = 'Press again to delete for good';
    setTimeout(() => { delete button.dataset.sure; button.textContent = label; }, 5000);
  });
  return button;
}

/** Put saved values into a form. */
export function fillForm(form, values) {
  for (const input of form.elements) {
    if (input.name && input.name in values) input.value = values[input.name] ?? '';
  }
}

/** Show a page that could not be loaded. */
export function problem(box, error) {
  box.replaceChildren(el('h1', {}, error.status === 404 ? 'Not found' : 'Something went wrong'), el('p', {}, error.message), el('p', {}, el('a', { href: '/' }, 'Go to the home page')));
}

export function setTitle(text) {
  document.title = `${text} | ${document.title.split(' | ').pop()}`;
}
