// Small helpers shared by the news, events and business pages.
import { el, handleForm } from './site.js';

export const $ = (id) => document.getElementById(id);
export const query = new URLSearchParams(location.search);
export const villages = { both: 'Both villages', cheslyn_hay: 'Cheslyn Hay', great_wyrley: 'Great Wyrley' };

// Event times are stored as UK clock time. Reading and writing them as UTC keeps them exactly as typed.
const local = (text) => new Date(text.replace(' ', 'T') + 'Z');
/** A moment stored in UTC, as UK date and time. */
export const postedAt = (utc) => new Date(utc.replace(' ', 'T') + 'Z').toLocaleString('en-GB', { timeZone: 'Europe/London', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' });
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

/** A "Report" button that opens the shared report box. */
export function reportButton(type, id) {
  return el('button', { type: 'button', className: 'linkish', onclick: () => openReport(type, id) }, 'Report');
}

function openReport(type, id) {
  const close = el('button', { type: 'button', className: 'plain', onclick: () => dialog.close() }, 'Cancel');
  const form = el('form', {},
    el('p', {}, 'Tell us what is wrong and our moderators will look at it. You do not need an account.'),
    el('label', {}, 'What is wrong? ', el('textarea', { name: 'reason', id: 'report-reason', rows: 4, maxLength: 500, required: true })),
    el('p', { hidden: true, className: 'notice' }),
    el('div', { className: 'row-actions' }, el('button', { type: 'submit' }, 'Send report'), close));
  const dialog = el('dialog', { ariaLabel: 'Report this' }, el('h2', {}, 'Report this'), form);
  dialog.addEventListener('close', () => dialog.remove());
  handleForm(form, 'reports', () => {
    form.querySelector('label').hidden = true;
    form.querySelector('button[type=submit]').hidden = true;
    close.textContent = 'Close';
  }, () => ({ type, id }));
  document.body.append(dialog);
  dialog.showModal();
}

/**
 * Read a picture from a file box, shrink it in the browser so it uploads quickly, and show it.
 * Returns a function giving the picture as text to send, or '' if none was chosen.
 */
export function pictureInput(input, preview) {
  let data = '';
  input.addEventListener('change', async () => {
    data = '';
    preview.replaceChildren();
    const file = input.files[0];
    if (!file) return;
    try {
      const bitmap = await createImageBitmap(file);
      const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
      const canvas = el('canvas', { width: Math.round(bitmap.width * scale), height: Math.round(bitmap.height * scale) });
      const pen = canvas.getContext('2d');
      pen.fillStyle = '#fff';
      pen.fillRect(0, 0, canvas.width, canvas.height);
      pen.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      data = canvas.toDataURL('image/jpeg', 0.88);
      preview.replaceChildren(canvas);
    } catch {
      input.value = '';
      preview.replaceChildren(el('p', { className: 'error' }, 'We cannot read that file. Choose a JPEG, PNG or WebP picture.'));
    }
  });
  return () => data;
}

export const photoUrl = (id, small = false) => `/api/photos/file?id=${id}${small ? '&size=small' : ''}`;

/** A photo in a grid, linking to its own page. */
export const photoTile = (photo) => el('a', { href: `/gallery.html?id=${photo.id}`, className: 'tile' },
  el('img', { src: photoUrl(photo.id, true), alt: '', loading: 'lazy' }),
  el('span', {}, photo.title, photo.year ? el('small', {}, String(photo.year)) : ''));
