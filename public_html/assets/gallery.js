// The picture gallery, and a single photo when the address has an id.
import { api, el } from './site.js';
import { $, empty, pager, paragraphs, photoTile, photoUrl, postedOn, problem, query, reportButton, setTitle, statusTag, villages } from './content.js';

async function load(page = 1) {
  const data = await api('photos?' + new URLSearchParams({ village: $('village').value, age: $('age').value, page }));
  $('list').replaceChildren(...(data.photos.length ? data.photos.map(photoTile) : [empty('No photos here yet', 'Have one to share? Old or new, we would love to see it.')]));
  $('pager').replaceChildren(...pager(data, (next) => { load(next); scrollTo(0, 0); }));
}

async function one(id) {
  const { item, can_edit: canEdit, newer, older } = await api('photos/item?id=' + encodeURIComponent(id));
  setTitle(item.title);
  const box = el('div', { className: 'page photo-page' });
  $('view').replaceChildren(box);
  box.append(
    el('p', {}, el('a', { href: '/gallery.html' }, 'All photos')),
    el('img', { src: photoUrl(item.id), alt: item.title, width: item.width, height: item.height }),
    el('h1', {}, item.title),
    statusTag(item.status) ?? '',
    el('p', { className: 'hint' }, [item.year && `Taken in ${item.year}`, item.village !== 'both' && villages[item.village], `shared by ${item.username ?? 'a former member'} on ${postedOn(item.created_at)}`].filter(Boolean).join(', ')),
    ...paragraphs(item.description),
    el('div', { className: 'row-actions' },
      newer ? el('a', { href: `/gallery.html?id=${newer}`, className: 'button plain' }, 'Newer') : '',
      older ? el('a', { href: `/gallery.html?id=${older}`, className: 'button plain' }, 'Older') : '',
      canEdit ? el('a', { href: `/photo-edit.html?id=${item.id}`, className: 'button plain' }, 'Edit') : ''),
    item.status === 'approved' ? el('p', {}, reportButton('photo', item.id)) : '');
}

try {
  if (query.has('id')) {
    await one(query.get('id'));
  } else {
    for (const name of ['village', 'age']) $(name).addEventListener('change', () => load());
    await load();
  }
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
