import { el } from './site.js';
import { postedOn, villages } from './content.js';

/** A news story in a list: heading, summary, date and village. */
export const storyCard = (item, heading = 'h2') => el('article', { className: 'story' },
  el(heading, {}, el('a', { href: `/news.html?id=${item.id}` }, item.title)),
  el('p', {}, item.summary),
  el('p', { className: 'hint' }, `${postedOn(item.published_at)}${item.village === 'both' ? '' : ', ' + villages[item.village]}`));
