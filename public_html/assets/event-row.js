import { el } from './site.js';
import { eventDate, eventTime, villages } from './content.js';

/** One event in a list, with its date as a block on the left. */
export const eventRow = (event) => el('li', {},
  el('span', { className: 'date' }, el('b', {}, eventDate(event.starts_at, { day: 'numeric' })), eventDate(event.starts_at, { month: 'short' })),
  el('div', {},
    el('a', { href: `/events.html?id=${event.id}` }, event.title),
    el('span', { className: 'hint' }, `${eventDate(event.starts_at, { weekday: 'long' })} ${eventTime(event.starts_at)}, ${event.venue}${event.village === 'both' ? '' : ', ' + villages[event.village]}`)));
