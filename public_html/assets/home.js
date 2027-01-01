// Fills the home page with the latest from each part of the site.
import { api, el, site } from './site.js';
import { $, photoTile, postedAt } from './content.js';
import { eventRow } from './event-row.js';
import { storyCard } from './story-card.js';

const { news, events, businesses, topics, photos } = await api('home').catch(() => ({ news: [], events: [], businesses: 0, topics: [], photos: [] }));
if (news.length) $('home-news').replaceChildren(...news.map((item) => storyCard(item, 'h3')), el('p', {}, el('a', { href: '/news.html' }, 'All local news')));
if (events.length) $('home-events').replaceChildren(el('ul', { className: 'agenda' }, ...events.map(eventRow)), el('p', {}, el('a', { href: '/events.html' }, 'See the full calendar')));
if (topics.length) {
  $('home-forum').replaceChildren(
    el('ul', { className: 'topics' }, ...topics.map((topic) => el('li', {}, el('a', { href: `/forum.html?topic=${topic.id}` }, topic.title),
      el('span', { className: 'hint' }, `${topic.category}, ${topic.replies} ${topic.replies === 1 ? 'reply' : 'replies'}, last post ${postedAt(topic.last_post_at)}`)))),
    el('p', {}, el('a', { href: '/forum.html' }, 'Go to the forum')));
}
if (photos.length) $('home-gallery').replaceChildren(el('div', { className: 'tiles small' }, ...photos.map(photoTile)), el('p', {}, el('a', { href: '/gallery.html' }, 'See all photos')));
if (businesses >= 5) $('home-count').textContent = `${businesses} businesses listed so far.`;
site.then((data) => { $('miles').textContent = data.radius_miles === 1 ? '1 mile' : `${data.radius_miles} miles`; });
