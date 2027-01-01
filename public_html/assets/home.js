// Fills the home page with the latest from each part of the site.
import { api, el, site } from './site.js';
import { $ } from './content.js';
import { eventRow } from './event-row.js';
import { storyCard } from './story-card.js';

const { news, events, businesses } = await api('home').catch(() => ({ news: [], events: [], businesses: 0 }));
if (news.length) $('home-news').replaceChildren(...news.map((item) => storyCard(item, 'h3')), el('p', {}, el('a', { href: '/news.html' }, 'All local news')));
if (events.length) $('home-events').replaceChildren(el('ul', { className: 'agenda' }, ...events.map(eventRow)), el('p', {}, el('a', { href: '/events.html' }, 'See the full calendar')));
if (businesses >= 5) $('home-count').textContent = `${businesses} businesses listed so far.`;
site.then((data) => { $('miles').textContent = data.radius_miles === 1 ? '1 mile' : `${data.radius_miles} miles`; });
