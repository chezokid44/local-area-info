// The admin area. The API checks permissions itself; hiding things here is only for tidiness.
import { api, el, handleForm, notice, site } from './site.js';
import { deleteButton, eventDate, eventWhen, photoUrl, postedAt, postedOn, villages } from './content.js';

const $ = (id) => document.getElementById(id);
const when = (utc) => utc ? new Date(utc.replace(' ', 'T') + 'Z').toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' }) : 'Never';
const cell = (label, ...children) => { const td = el('td', {}, ...children); td.dataset.label = label; return td; };
const hint = (text) => el('span', { className: 'hint' }, text);
const message = (text, kind) => notice($('message'), text, kind);
const roleNames = { member: 'Member', moderator: 'Moderator', admin: 'Admin' };
let me;
let page = 1;
let banTarget;

async function run(task) {
  try {
    const reply = await task();
    if (reply?.message) message(reply.message, 'good');
  } catch (error) {
    message(error.message, 'bad');
  }
}

async function loadOverview() {
  const data = await api('admin/overview');
  $('figures').replaceChildren(...[['Members', data.members], ['Joined this week', data.new_this_week], ['Waiting to confirm email', data.unconfirmed], ['Active bans', data.bans], ['Waiting for approval', data.waiting], ['Open reports', data.reports]]
    .map(([name, value]) => el('div', {}, el('dt', {}, name), el('dd', {}, String(value)))));
  $('my-ip').textContent = data.your_ip;
  const actions = { ban: 'Banned', unban: 'Removed ban on', role: 'Changed role of', settings: '',
    approve: 'Approved', reject: 'Turned down', news: 'Saved news story', event: 'Saved event', business: 'Saved listing',
    undo: 'Undid an edit to', release: 'Removed the owner of', delete: 'Deleted', hide: 'Hid', restore: 'Restored', topic: 'Changed topic', section: 'Forum section', photo: 'Saved photo', keep: 'Kept after a report:', word: 'Blocked words:' };
  $('log').replaceChildren(...data.log.map((entry) => el('tr', {},
    cell('When', when(entry.created_at)),
    cell('Who', entry.username ?? 'Deleted account'),
    cell('What', `${actions[entry.action] ?? entry.action} ${entry.detail}`.trim()))));
  $('log-empty').hidden = data.log.length > 0;
}

async function loadUsers() {
  const data = await api('admin/users?' + new URLSearchParams({ q: $('q').value, page }));
  $('users').replaceChildren(...data.users.map((user) => {
    const actions = el('div', { className: 'row-actions' });
    if (me.role === 'admin' && user.id !== me.id) {
      const select = el('select', { ariaLabel: `Role for ${user.username}` },
        ...Object.entries(roleNames).map(([value, name]) => el('option', { value, selected: value === user.role }, name)));
      select.addEventListener('change', () => run(async () => {
        try { return await api('admin/users/role', { user_id: user.id, role: select.value }); }
        finally { await loadUsers(); }
      }));
      actions.append(select);
    }
    if (user.role === 'member' && !user.banned) {
      actions.append(el('button', { type: 'button', className: 'small', onclick: () => openBan(user) }, 'Ban'));
    }
    if (me.role === 'admin' && user.role === 'member') {
      const button = deleteButton('Delete', () => run(async () => {
        const reply = await api('admin/users/delete', { user_id: user.id });
        await loadUsers();
        return reply;
      }));
      button.classList.add('small');
      button.title = 'Delete this account and everything it posted';
      actions.append(button);
    }
    return el('tr', {},
      cell('Person', el('strong', {}, user.username), ' ', user.banned ? el('span', { className: 'tag' }, 'Banned') : '', hint(user.email)),
      cell('Role', roleNames[user.role], user.email_verified_at ? null : hint('Email not confirmed')),
      cell('IP address', user.last_ip ?? user.signup_ip ?? 'Unknown'),
      cell('Last seen', when(user.last_seen_at)),
      cell('', actions));
  }));
  $('users-count').textContent = data.total === 1 ? '1 person' : `${data.total} people`;
  $('page').textContent = `Page ${data.page} of ${data.pages}`;
  $('prev').disabled = data.page <= 1;
  $('next').disabled = data.page >= data.pages;
}

function openBan(user) {
  banTarget = user;
  $('ban-title').textContent = `Ban ${user.username}?`;
  const ip = user.last_ip ?? user.signup_ip;
  $('ban-ip').textContent = ip ?? 'none known';
  const form = $('ban-user');
  form.reset();
  form.elements.include_ip.disabled = !ip;
  $('ban-dialog').showModal();
}

async function loadBans() {
  const { bans } = await api('admin/bans');
  const types = { email: 'Email', username: 'Username', ip: 'IP address' };
  $('bans').replaceChildren(...bans.map((ban) => el('tr', {},
    cell('Banned', el('strong', {}, ban.value), hint(types[ban.type])),
    cell('Reason', ban.reason || 'None given'),
    cell('Ends', ban.expired ? 'Expired' : ban.expires_at ? when(ban.expires_at) : 'Never'),
    cell('Added by', ban.created_by ?? 'Deleted account', hint(when(ban.created_at))),
    cell('', el('button', { type: 'button', className: 'plain small', onclick: () => run(async () => {
      const reply = await api('admin/bans/remove', { id: ban.id });
      await loadBans();
      return reply;
    }) }, 'Remove')))));
  $('bans-empty').hidden = bans.length > 0;
}

async function loadSettings() {
  const data = await api('site');
  const fields = $('settings').elements;
  for (const name of ['site_name', 'tagline', 'operator_name', 'contact_email', 'radius_miles']) fields[name].value = data[name];
  fields.registration_open.checked = data.registration_open;
}

async function loadApprovals() {
  const data = await api('admin/approvals');
  const item = (type, entry, title, person, ...lines) => {
    const note = el('input', { maxLength: 500, ariaLabel: `Message to ${person}` });
    const decide = (approve) => run(async () => {
      const reply = await api('admin/approvals', { type, id: entry.id, approve, note: note.value });
      await loadApprovals();
      return reply;
    });
    return el('article', { className: 'queue' },
      el('h3', {}, title),
      ...lines.filter(Boolean).map((line) => typeof line === 'string' ? el('p', { className: 'written' }, line) : line),
      el('label', {}, 'Message to send with your decision ', el('small', {}, 'You can leave this empty.'), note),
      el('div', { className: 'row-actions' },
        el('button', { type: 'button', onclick: () => decide(true) }, 'Approve'),
        el('button', { type: 'button', className: 'plain', onclick: () => decide(false) }, 'Turn down')));
  };
  const group = (title, entries) => entries.length ? [el('h2', {}, title), ...entries] : [];
  const repeats = { weekly: 'every week', fortnightly: 'every two weeks', monthly: 'every month' };
  const all = [
    ...group('Business claims', data.claims.map((c) => item('claim', c, c.name, c.username,
      el('p', {}, el('strong', {}, c.username), ` (${c.email}) says this is their business.`),
      `Their proof: ${c.proof}`,
      el('p', { className: 'hint' }, `On the listing: ${[c.phone, c.business_email, c.website].filter(Boolean).join(', ') || 'no contact details'}. `, el('a', { href: `/businesses.html?id=${c.business_id}` }, 'Open the listing'))))),
    ...group('New businesses', data.businesses.map((b) => item('business', b, b.name, b.username ?? 'them',
      el('p', { className: 'hint' }, `${b.category}. ${[b.address, b.town, b.postcode].filter(Boolean).join(', ')}, ${Number(b.miles)} miles away. From ${b.username ?? 'a deleted account'}.`),
      b.description, [b.phone, b.email, b.website].filter(Boolean).join(', ')))),
    ...group('Photos', data.photos.map((p) => item('photo', p, p.title, p.username ?? 'them',
      el('a', { href: `/gallery.html?id=${p.id}` }, el('img', { src: photoUrl(p.id, true), alt: p.title })),
      el('p', { className: 'hint' }, `${p.year ? `Taken in ${p.year}. ` : ''}From ${p.username ?? 'a deleted account'}.`), p.description))),
    ...group('Events', data.events.map((e) => item('event', e, e.title, e.username ?? 'them',
      el('p', { className: 'hint' }, `${eventWhen(e)}${e.repeats === 'no' ? '' : `, ${repeats[e.repeats]} until ${eventDate(e.repeat_until + ' 00:00:00')}`}. ${e.venue}. From ${e.username ?? 'a deleted account'}.`),
      e.description))),
  ];
  $('queue').replaceChildren(...(all.length ? all : [el('p', {}, 'Nothing is waiting.')]));
  setCount('approvals', 'Approvals', data.claims.length + data.businesses.length + data.events.length + data.photos.length);
}

function setCount(name, label, count) {
  tabs.find((tab) => tab.dataset.tab === name).textContent = count ? `${label} (${count})` : label;
}

async function loadReports() {
  const { reports } = await api('admin/reports');
  const kinds = { post: 'Forum post', photo: 'Photo', event: 'Event', business: 'Business' };
  const link = (r) => ({ post: `/forum.html?topic=${r.topic_id}`, photo: `/gallery.html?id=${r.id}`, event: `/events.html?id=${r.id}`, business: `/businesses.html?id=${r.id}` })[r.type];
  const decide = (r, hide) => run(async () => {
    const reply = await api('admin/reports', { type: r.type, id: r.id, hide });
    await loadReports();
    return reply;
  });
  $('reports').replaceChildren(...(reports.length ? reports.map((r) => el('article', { className: 'queue' },
    el('h3', {}, el('a', { href: link(r) }, r.title)),
    el('p', { className: 'hint' }, `${kinds[r.type]} by ${r.author ?? 'nobody in particular'}${r.hidden ? '. Already hidden' : ''}.`),
    r.type === 'photo' ? el('img', { src: photoUrl(r.id, true), alt: r.title }) : '',
    r.text ? el('blockquote', { className: 'written' }, r.text) : '',
    ...r.reasons.map((reason) => el('p', { className: 'written' }, el('strong', {}, `${reason.username ?? 'A visitor'}: `), reason.reason, el('span', { className: 'hint' }, ` ${postedAt(reason.created_at)}`))),
    el('div', { className: 'row-actions' },
      el('button', { type: 'button', onclick: () => decide(r, true) }, 'Hide it'),
      el('button', { type: 'button', className: 'plain', onclick: () => decide(r, false) }, 'Keep it and close'),
      r.author ? el('a', { className: 'button plain', href: '/admin.html?q=' + encodeURIComponent(r.author) + '#people' }, `Find ${r.author}`) : ''))) : [el('p', {}, 'No open reports.')]));
  setCount('reports', 'Reports', reports.length);
}

async function loadMessages() {
  const { messages } = await api('admin/messages');
  $('messages').replaceChildren(...(messages.length ? messages.map((m) => el('article', { className: 'queue' },
    el('h3', {}, m.about),
    el('p', { className: 'hint' }, `${m.name}, `, el('a', { href: `mailto:${m.email}?subject=${encodeURIComponent('Your message to us')}` }, m.email), `, ${postedAt(m.created_at)}${m.status === 'closed' ? '. Done' : ''}`),
    el('p', { className: 'written' }, m.body),
    m.status === 'open' ? el('div', { className: 'row-actions' }, el('button', { type: 'button', onclick: () => run(async () => {
      const reply = await api('admin/messages/close', { id: m.id });
      await loadMessages();
      return reply;
    }) }, 'Mark as done')) : '')) : [el('p', {}, 'No messages yet. They come from the contact page.')]));
  setCount('messages', 'Messages', messages.filter((m) => m.status === 'open').length);
}

async function loadChecks() {
  const { checks } = await api('admin/checks');
  const words = { good: 'OK', warn: 'Check', bad: 'Fix' };
  $('checks').replaceChildren(...checks.map((check) => el('li', {},
    el('span', { className: 'result ' + check.result }, words[check.result]), el('div', {}, el('strong', {}, check.name), el('p', {}, check.detail)))));
}

async function loadForum() {
  const { categories } = await api('forum');
  const row = (section) => {
    const form = el('form', { className: 'queue' }, el('div', { className: 'bar' },
      el('label', {}, 'Name ', el('input', { name: 'name', value: section?.name ?? '', maxLength: 60, required: true })),
      el('label', {}, 'Description ', el('input', { name: 'description', value: section?.description ?? '', maxLength: 200 })),
      el('label', { className: 'narrow' }, 'Order ', el('input', { name: 'position', type: 'number', min: 1, max: 999, value: section ? section.position : '' })),
      el('button', { type: 'submit' }, section ? 'Save' : 'Add section'),
      section && !section.topics ? el('button', { type: 'button', className: 'plain', onclick: () => run(async () => {
        const reply = await api('admin/forum/section/delete', { id: section.id });
        await loadForum();
        return reply;
      }) }, 'Delete') : ''));
    handleForm(form, 'admin/forum/section', (reply) => { message(reply.message, 'good'); run(loadForum); }, () => ({ id: section?.id ?? 0 }));
    return form;
  };
  $('forum-sections').replaceChildren(...categories.map(row), el('h3', {}, 'Add a section'), row(null));
}

async function loadNews() {
  const { news } = await api('admin/news');
  $('stories').replaceChildren(...news.map((item) => el('tr', {},
    cell('Story', el('a', { href: `/news-edit.html?id=${item.id}` }, item.title)),
    cell('Village', villages[item.village]),
    cell('Published', item.published_at ? postedOn(item.published_at) : 'Draft'))));
}

async function loadWords() {
  const { words } = await api('admin/words');
  $('words').replaceChildren(...words.map((word) => el('button', { type: 'button', className: 'plain small', ariaLabel: `Remove ${word.word}`, onclick: () => run(async () => {
    const reply = await api('admin/words/remove', { id: word.id });
    await loadWords();
    return reply;
  }) }, word.inside ? `${word.word} (anywhere)` : word.word)));
}

const loaders = { approvals: loadApprovals, reports: loadReports, messages: loadMessages, checks: loadChecks, forum: loadForum, news: loadNews, words: loadWords, overview: loadOverview, people: loadUsers, bans: loadBans, settings: loadSettings };
const tabs = [...document.querySelectorAll('[role=tab]')];

function show(name) {
  message('');
  for (const tab of tabs) {
    const on = tab.dataset.tab === name;
    tab.setAttribute('aria-selected', String(on));
    tab.tabIndex = on ? 0 : -1;
    $('tab-' + tab.dataset.tab).hidden = !on;
    if (on) tab.scrollIntoView({ block: 'nearest', inline: 'center' });
  }
  run(loaders[name]);
}

tabs.forEach((tab, i) => {
  tab.addEventListener('click', () => show(tab.dataset.tab));
  tab.addEventListener('keydown', (event) => {
    const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
    if (!step) return;
    const visible = tabs.filter((t) => !t.hidden);
    const next = visible[(visible.indexOf(tab) + step + visible.length) % visible.length];
    next.focus();
    show(next.dataset.tab);
  });
});

$('test-email').addEventListener('click', () => run(() => api('admin/checks/email', {})));
$('search').addEventListener('submit', (event) => { event.preventDefault(); page = 1; run(loadUsers); });
$('prev').addEventListener('click', () => { page--; run(loadUsers); });
$('next').addEventListener('click', () => { page++; run(loadUsers); });
$('ban-cancel').addEventListener('click', () => $('ban-dialog').close());
handleForm($('ban-user'), 'admin/users/ban', (reply) => {
  $('ban-dialog').close();
  message(reply.message, 'good');
  run(loadUsers);
}, () => ({ user_id: banTarget.id, days: Number($('ban-user').elements.days.value) }));
handleForm($('add-ban'), 'admin/bans', () => {
  $('add-ban').elements.value.value = '';
  run(loadBans);
}, () => ({ days: Number($('add-ban').elements.days.value) }));
handleForm($('add-word'), 'admin/words', () => { $('add-word').reset(); run(loadWords); });
handleForm($('settings'), 'admin/settings');

const { user } = await site;
if (!user || user.role === 'member') {
  location.replace(user ? '/' : '/login.html');
} else {
  me = user;
  const adminOnly = ['settings', 'forum', 'messages', 'checks'];
  for (const tab of tabs) tab.hidden = adminOnly.includes(tab.dataset.tab) && me.role !== 'admin';
  $('q').value = new URLSearchParams(location.search).get('q') ?? '';
  $('admin').hidden = false;
  const { waiting, reports, messages } = await site;
  setCount('approvals', 'Approvals', waiting);
  setCount('reports', 'Reports', reports);
  setCount('messages', 'Messages', messages);
  const start = location.hash.slice(1);
  show(start in loaders && (!adminOnly.includes(start) || me.role === 'admin') ? start : reports ? 'reports' : waiting ? 'approvals' : messages ? 'messages' : 'overview');
}
