import { el } from './site.js';
import { photoUrl, postedOn, villages } from './content.js';

/** A news story in a list: heading, summary, date and village. */
export const storyCard = (item, heading = 'h2') => el('article', { className: item.photo_id ? 'story pictured' : 'story' },
  item.photo_id ? el('img', { src: photoUrl(item.photo_id, true), alt: '', loading: 'lazy' }) : null,
  el(heading, {}, el('a', { href: `/news.html?id=${item.id}` }, item.title)),
  el('p', {}, item.summary),
  el('p', { className: 'hint' }, `${postedOn(item.published_at)}${item.village === 'both' ? '' : ', ' + villages[item.village]}`));
