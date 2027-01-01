// The business directory, and a single listing when the address has an id.
import { api, el, handleForm, notice, site } from './site.js';
import { $, empty, fillSelect, pager, paragraphs, postedOn, problem, query, reportButton, setTitle, statusTag } from './content.js';

const away = ({ town, miles }) => ['Cheslyn Hay', 'Great Wyrley'].includes(town) ? 'In the villages' : `${Number(miles)} ${Number(miles) === 1 ? 'mile' : 'miles'} away`;

async function load(page = 1) {
  const values = Object.fromEntries([...new FormData($('search'))].filter(([, value]) => value));
  history.replaceState(null, '', '?' + new URLSearchParams(page > 1 ? { ...values, page } : values));
  const data = await api('businesses?' + new URLSearchParams({ ...values, page }));
  $('count').textContent = data.total === 1 ? '1 business' : `${data.total} businesses`;
  $('list').replaceChildren(...(data.businesses.length ? data.businesses.map((business) => el('article', { className: 'listing' },
    el('h2', {}, el('a', { href: `/businesses.html?id=${business.id}` }, business.name)),
    el('p', { className: 'hint' }, `${business.category}, ${business.town}. ${away(business)}.`),
    el('p', {}, business.description.length === 160 ? business.description.replace(/\s+\S*$/, '') + '...' : business.description),
    business.phone ? el('p', {}, el('a', { href: 'tel:' + business.phone.replace(/[^\d+]/g, '') }, business.phone)) : null))
    : [empty('No businesses found', Object.keys(values).length ? 'Try fewer words, or a wider area.' : 'The first listings will appear here soon.')]));
  $('pager').replaceChildren(...pager(data, (next) => { load(next); scrollTo(0, 0); }));
}

async function search() {
  const options = await api('businesses/options');
  fillSelect($('category'), options.categories, 'All categories');
  fillSelect($('town'), options.towns, 'All towns');
  fillSelect($('miles'), [2, 5, 10, 15, 20].filter((miles) => miles < options.radius).map((miles) => [miles, `Within ${miles} miles`]), 'Any distance');
  for (const name of ['q', 'category', 'town', 'miles']) $(name).value = query.get(name) ?? '';
  for (const name of ['category', 'town', 'miles']) $(name).addEventListener('change', () => load());
  $('search').addEventListener('submit', (event) => { event.preventDefault(); load(); });
  await load(Number(query.get('page')) || 1);
}

const names = { name: 'Name', category: 'Category', description: 'Description', address: 'Address', town: 'Town', postcode: 'Postcode', phone: 'Phone', email: 'Email', website: 'Website', hours: 'Opening hours' };

async function showHistory(id) {
  const box = $('history');
  const { owner, changes } = await api('admin/businesses/history?id=' + id);
  const act = (path, data) => async () => {
    try { await api(path, data); location.reload(); } catch (error) { notice($('staff-message'), error.message, 'bad'); }
  };
  box.replaceChildren(
    el('h2', {}, 'For staff'),
    el('p', { id: 'staff-message', hidden: true }),
    el('p', {}, owner ? `Looked after by ${owner}. ` : 'Nobody has claimed this listing. '),
    owner ? el('p', {}, el('button', { type: 'button', className: 'plain small', onclick: act('admin/businesses/release', { id }) }, 'Remove the owner')) : '',
    el('h3', {}, 'Edits'),
    ...(changes.length ? changes.map((change) => el('div', { className: 'change' },
      el('p', {}, el('strong', {}, change.username ?? 'Deleted account'), `, ${postedOn(change.created_at)}`),
      ...change.fields.map((field) => el('p', {}, `${names[field.field]}: `, el('del', {}, field.before || 'empty'), ' ', el('ins', {}, field.after || 'empty'))),
      el('button', { type: 'button', className: 'plain small', onclick: act('admin/businesses/undo', { id: change.id }) }, 'Undo this edit')))
      : [el('p', { className: 'hint' }, 'No edits yet.')]));
  box.hidden = false;
}

async function one(id) {
  const [{ item, can_edit: canEdit, claim_waiting: waiting }, { user }] = await Promise.all([api('businesses/item?id=' + encodeURIComponent(id)), site]);
  setTitle(item.name);
  const row = (name, value) => value ? [el('dt', {}, name), el('dd', {}, value)] : [];
  const address = [item.address, item.town, item.postcode].filter(Boolean).join(', ');
  const box = el('div', { className: 'page' });
  $('view').className = 'band';
  $('view').replaceChildren(box);
  box.append(
    el('p', {}, el('a', { href: '/businesses.html' }, 'All businesses')),
    el('h1', {}, item.name),
    statusTag(item.status) ?? '',
    el('p', { className: 'hint' }, `${item.category}. ${away(item)}.`),
    ...paragraphs(item.description),
    el('dl', { className: 'facts' },
      ...row('Address', el('a', { href: 'https://www.openstreetmap.org/search?query=' + encodeURIComponent(item.postcode) }, address)),
      ...row('Phone', item.phone && el('a', { href: 'tel:' + item.phone.replace(/[^\d+]/g, '') }, item.phone)),
      ...row('Email', item.email && el('a', { href: 'mailto:' + item.email }, item.email)),
      ...row('Website', /^https?:\/\//i.test(item.website) && el('a', { href: item.website, rel: 'nofollow noopener' }, item.website.replace(/^https?:\/\//i, ''))),
      ...row('Opening hours', item.hours && el('span', { className: 'written' }, item.hours))),
    canEdit ? el('p', {}, el('a', { href: `/business-edit.html?id=${item.id}`, className: 'button plain' }, 'Edit this listing')) : '',
    item.status === 'approved' ? el('p', {}, reportButton('business', item.id)) : '');
  if (user && user.role !== 'member') await showHistory(item.id);
  if (!item.claimed && !canEdit && item.status === 'approved') {
    $('claim').hidden = false;
    $('claim-login').href = '/login.html?next=' + encodeURIComponent(location.pathname + location.search);
    $('claim-guest').hidden = Boolean(user);
    $('claim-form').hidden = !user || waiting;
    $('claim-waiting').hidden = !waiting;
    handleForm($('claim-form'), 'businesses/claim', (reply) => {
      $('claim-form').hidden = true;
      $('claim-waiting').hidden = false;
      $('claim-waiting').textContent = reply.message;
    }, () => ({ id: item.id }));
  }
}

try {
  await (query.has('id') ? one(query.get('id')) : search());
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
