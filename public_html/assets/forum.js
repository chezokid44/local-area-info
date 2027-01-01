// The forum: sections, lists of topics, and a single topic with its replies.
import { api, el, handleForm, notice, site } from './site.js';
import { $, deleteButton, empty, fillSelect, pager, paragraphs, postedAt, problem, query, reportButton, setTitle } from './content.js';

const count = (n, word) => `${n} ${n === 1 ? word : word === 'reply' ? 'replies' : word + 's'}`;
const loginLink = () => '/login.html?next=' + encodeURIComponent(location.pathname + location.search);

const topicRow = (topic) => el('li', {},
  el('a', { href: `/forum.html?topic=${topic.id}` }, topic.title), ' ',
  topic.pinned ? el('span', { className: 'tag quiet' }, 'Pinned') : '', topic.locked ? el('span', { className: 'tag quiet' }, 'Closed') : '', topic.hidden ? el('span', { className: 'tag' }, 'Hidden') : '',
  el('span', { className: 'hint' }, [topic.username && 'by ' + topic.username, topic.category, count(topic.replies, 'reply'), 'last post ' + postedAt(topic.last_post_at)].filter(Boolean).join(', ')));

async function home() {
  const [{ categories }, { topics }] = await Promise.all([api('forum'), api('forum/topics')]);
  $('sections').replaceChildren(...categories.map((section) => el('a', { href: `/forum.html?category=${section.id}`, className: 'section' },
    el('strong', {}, section.name), el('span', {}, section.description), el('small', {}, count(section.topics, 'topic')))));
  $('latest').replaceChildren(topics.length ? el('ul', { className: 'topics' }, ...topics.slice(0, 10).map(topicRow)) : empty('Nobody has posted yet', 'Be the first to say hello.'));
}

async function list(page = 1) {
  const category = query.get('category') ?? '';
  const q = query.get('q') ?? '';
  const data = await api('forum/topics?' + new URLSearchParams({ category, q, page }));
  const title = q ? `Topics about "${q}"` : data.category?.name ?? 'All topics';
  setTitle(title);
  $('title').textContent = title;
  $('intro').textContent = q ? '' : data.category?.description ?? '';
  $('back').hidden = false;
  $('new').href = '/forum-new.html' + (category ? `?category=${encodeURIComponent(category)}` : '');
  $('sections').hidden = true;
  $('latest-title').hidden = true;
  $('q').value = q;
  $('latest').replaceChildren(data.topics.length ? el('ul', { className: 'topics' }, ...data.topics.map(topicRow))
    : empty(q ? 'Nothing found' : 'No topics here yet', q ? 'Try a different word.' : 'Start the first one.'),
  el('div', { className: 'pager' }, ...pager(data, (next) => { list(next); scrollTo(0, 0); })));
}

async function topic(id, page) {
  const [data, { user }] = await Promise.all([api('forum/topic?' + new URLSearchParams({ id, page })), site]);
  const staff = user && user.role !== 'member';
  const box = $('box');
  const again = (next = data.page) => topic(id, next);
  setTitle(data.topic.title);
  history.replaceState(null, '', `?topic=${data.topic.id}` + (data.page > 1 ? `&page=${data.page}` : ''));

  const message = el('p', { hidden: true });
  const attempt = async (task) => {
    try { notice(message, (await task())?.message ?? '', 'good'); } catch (error) { notice(message, error.message, 'bad'); message.scrollIntoView({ block: 'center' }); }
  };
  const turn = () => pager(data, (next) => { again(next); scrollTo(0, 0); });

  const posts = data.posts.map((post, i) => {
    const text = el('div', { className: 'stack' }, ...(post.body ? paragraphs(post.body) : [el('p', { className: 'hint' }, 'This post has been removed.')]));
    const actions = el('div', { className: 'post-actions' });
    if (post.can_edit) {
      actions.append(
        el('button', { type: 'button', className: 'linkish', onclick: () => edit(post, text, actions) }, 'Edit'),
        Object.assign(deleteButton('Delete', () => attempt(async () => {
          const reply = await api('forum/posts/delete', { id: post.id });
          if (reply.topic_gone) location.href = '/forum.html'; else await again();
        })), { className: 'linkish' }));
    } else if (!post.hidden) {
      actions.append(reportButton('post', post.id));
    }
    if (staff) {
      actions.append(el('button', { type: 'button', className: 'linkish', onclick: () => attempt(async () => {
        const reply = await api('admin/forum/post', { id: post.id, hidden: !post.hidden });
        await again();
        return reply;
      }) }, post.hidden ? 'Restore' : i === 0 && data.first ? 'Hide topic' : 'Hide'));
      if (post.username && post.role === 'member') actions.append(el('a', { href: '/admin.html?q=' + encodeURIComponent(post.username) + '#people' }, 'Find in admin'));
    }
    return el('article', { className: 'post' + (post.hidden ? ' gone' : ''), id: 'post-' + post.id },
      el('p', { className: 'by' }, el('strong', {}, post.username ?? 'Deleted account'), ' ',
        post.role && post.role !== 'member' ? el('span', { className: 'tag quiet' }, post.role === 'admin' ? 'Admin' : 'Moderator') : '', post.hidden && staff ? el('span', { className: 'tag' }, 'Hidden') : '',
        el('span', { className: 'hint' }, postedAt(post.created_at) + (post.edited_at && !post.hidden ? ', edited' : ''))),
      text, actions);
  });

  function edit(post, text, actions) {
    const form = el('form', {}, el('label', {}, 'Change your post ', el('textarea', { name: 'body', rows: 6, maxLength: 5000, value: post.body })),
      el('div', { className: 'row-actions' }, el('button', { type: 'submit' }, 'Save'), el('button', { type: 'button', className: 'plain', onclick: () => again() }, 'Cancel')));
    handleForm(form, 'forum/posts/edit', () => again(), () => ({ id: post.id }));
    text.replaceChildren(form);
    actions.remove();
    form.elements.body.focus();
  }

  let reply;
  if (data.topic.locked && !staff) {
    reply = el('p', { className: 'notice' }, 'This topic is closed to new replies.');
  } else if (!user) {
    reply = el('p', { className: 'notice' }, el('a', { href: loginLink() }, 'Log in'), ' or ', el('a', { href: '/signup.html' }, 'sign up'), ' to reply.');
  } else {
    reply = el('form', {}, el('label', {}, 'Your reply ', el('textarea', { name: 'body', id: 'reply', rows: 5, maxLength: 5000, required: true })),
      el('div', { className: 'row-actions' }, el('button', { type: 'submit' }, 'Post reply')));
    handleForm(reply, 'forum/posts', async () => {
      await topic(id, 'last');
      document.querySelector('.post:last-of-type')?.scrollIntoView({ block: 'center' });
    }, () => ({ topic_id: data.topic.id }));
  }

  box.className = 'page';
  box.replaceChildren(
    el('p', {}, el('a', { href: '/forum.html' }, 'Forum'), ' / ', el('a', { href: `/forum.html?category=${data.topic.category_id}` }, data.topic.category)),
    el('h1', {}, data.topic.title), message,
    el('div', { className: 'pager' }, ...turn()),
    el('div', { className: 'posts' }, ...posts),
    el('div', { className: 'pager' }, ...turn()),
    reply);
  if (staff) box.append(await staffTools(data.topic, attempt));
}

async function staffTools(item, attempt) {
  const { categories } = await api('forum');
  const section = el('select', { name: 'category_id' });
  fillSelect(section, categories.map((c) => [String(c.id), c.name]));
  section.value = String(item.category_id);
  const check = (name, label) => el('label', { className: 'check' }, el('input', { type: 'checkbox', name, checked: Boolean(item[name]) }), label);
  const form = el('form', { className: 'empty' }, el('h2', {}, 'For staff'), check('pinned', ' Keep at the top of the list'), check('locked', ' Close to new replies'),
    el('label', {}, 'Section ', section), el('div', { className: 'row-actions' }, el('button', { type: 'submit', className: 'plain' }, 'Save')));
  handleForm(form, 'admin/forum/topic', null, () => ({ id: item.id }));
  return form;
}

try {
  if (query.has('topic')) await topic(query.get('topic'), query.get('page') ?? 1);
  else if (query.has('category') || query.get('q')) await list();
  else await home();
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
