// The events calendar, and a single event when the address has an id.
import { api, el } from './site.js';
import { $, empty, eventDate, eventTime, eventWhen, paragraphs, problem, query, reportButton, setTitle, statusTag, villages } from './content.js';
import { eventRow } from './event-row.js';

const pad = (n) => String(n).padStart(2, '0');
let month = query.get('month') ?? '';

function step(by) {
  const date = new Date(month + '-01T00:00Z');
  date.setUTCMonth(date.getUTCMonth() + by);
  month = `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}`;
  load();
}

async function load() {
  const data = await api('events?' + new URLSearchParams({ month, village: $('village').value }));
  month = data.month;
  history.replaceState(null, '', '?month=' + month);
  $('month').textContent = eventDate(month + '-01 00:00:00', { month: 'long', year: 'numeric' });

  // Monday-first weeks, with blanks before the 1st and after the last day.
  const first = new Date(month + '-01T00:00Z');
  const before = (first.getUTCDay() + 6) % 7;
  const days = new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate();
  const cells = Array.from({ length: Math.ceil((before + days) / 7) * 7 }, (_, i) => {
    const day = i - before + 1;
    if (day < 1 || day > days) return el('td', { className: 'blank' });
    const date = `${month}-${pad(day)}`;
    const on = data.events.filter((event) => event.starts_at.slice(0, 10) <= date && event.ends_at > date + ' 00:00:00');
    const td = el('td', { className: date === data.today ? 'today' : '' }, el('span', { className: 'day' }, String(day)),
      ...on.map((event) => el('a', { href: `/events.html?id=${event.id}` },
        event.starts_at.startsWith(date) ? el('small', {}, eventTime(event.starts_at) + ' ') : '', event.title)));
    if (date === data.today) td.setAttribute('aria-current', 'date');
    return td;
  });
  $('grid').replaceChildren(...Array.from({ length: cells.length / 7 }, (_, i) => el('tr', {}, ...cells.slice(i * 7, i * 7 + 7))));

  const left = data.events.filter((event) => event.ends_at > data.today);
  $('list').replaceChildren(left.length ? el('ul', { className: 'agenda' }, ...left.map(eventRow))
    : empty('Nothing listed', month < data.today.slice(0, 7) ? 'This month has been and gone.' : 'Know of something happening? Add it to the calendar.'));
}

const repeatText = { weekly: 'Every week', fortnightly: 'Every two weeks', monthly: 'Every month, on the same weekday' };

async function one(id) {
  const { item, next, can_edit: canEdit } = await api('events/item?id=' + encodeURIComponent(id));
  setTitle(item.title);
  const row = (name, ...value) => [el('dt', {}, name), el('dd', {}, ...value)];
  const box = el('div', { className: 'page' });
  $('view').replaceChildren(box);
  box.append(
    el('p', {}, el('a', { href: '/events.html' }, 'All events')),
    el('h1', {}, item.title),
    statusTag(item.status) ?? '',
    el('dl', { className: 'facts' },
      ...row('When', next.length ? eventWhen(next[0]) : `${eventWhen(item)} (finished)`),
      ...(item.repeats === 'no' ? [] : row('Repeats', `${repeatText[item.repeats]} until ${eventDate(item.repeat_until + ' 00:00:00')}`)),
      ...(next.length > 1 ? row('Then', next.slice(1).map((d) => eventDate(d.starts_at)).join('; ')) : []),
      ...row('Where', `${item.venue}${item.village === 'both' ? '' : ', ' + villages[item.village]}`)),
    ...paragraphs(item.description),
    canEdit ? el('p', {}, el('a', { href: `/event-edit.html?id=${item.id}`, className: 'button plain' }, 'Edit this event')) : '',
    item.status === 'approved' ? el('p', {}, reportButton('event', item.id)) : '');
}

try {
  if (query.has('id')) {
    await one(query.get('id'));
  } else {
    $('village').addEventListener('change', load);
    $('prev').addEventListener('click', () => step(-1));
    $('next').addEventListener('click', () => step(1));
    await load();
  }
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
