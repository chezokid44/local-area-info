// The news list, and a single story when the address has an id.
import { api, el } from './site.js';
import { $, empty, pager, paragraphs, photoUrl, postedOn, problem, query, setTitle, villages } from './content.js';
import { storyCard } from './story-card.js';

async function load(page = 1) {
  const data = await api('news?' + new URLSearchParams({ village: $('village').value, page }));
  $('list').replaceChildren(...(data.news.length ? data.news.map((item) => storyCard(item)) : [empty('No stories yet', 'Updates from the villages will appear here.')]));
  $('pager').replaceChildren(...pager(data, (next) => { load(next); scrollTo(0, 0); }));
}

async function story(id) {
  const { item, can_edit: canEdit } = await api('news/item?id=' + encodeURIComponent(id));
  setTitle(item.title);
  const box = el('div', { className: 'page' });
  $('view').replaceChildren(box);
  box.append(
    el('p', {}, el('a', { href: '/news.html' }, 'All news')),
    el('h1', {}, item.title),
    el('p', { className: 'hint' }, item.published_at
      ? `${postedOn(item.published_at)}${item.author ? ' by ' + item.author : ''}. ${item.village === 'both' ? 'Cheslyn Hay and Great Wyrley' : villages[item.village]}.`
      : 'Draft. Only staff can see this.'),
    el('p', { className: 'summary' }, item.summary),
    item.photo_id ? el('img', { className: 'lead-photo', src: photoUrl(item.photo_id), alt: item.photo_alt, width: item.photo_width, height: item.photo_height }) : '',
    ...paragraphs(item.body),
    canEdit ? el('p', {}, el('a', { href: `/news-edit.html?id=${item.id}`, className: 'button plain' }, 'Edit this story')) : '');
}

try {
  if (query.has('id')) {
    await story(query.get('id'));
  } else {
    $('village').addEventListener('change', () => load());
    await load();
  }
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
