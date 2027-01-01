// Writing and changing news stories. Moderators and admins only; the API checks.
import { api, handleForm, needLogin } from './site.js';
import { $, deleteButton, fillForm, problem, query } from './content.js';

const user = await needLogin();
const id = Number(query.get('id')) || 0;
const form = $('form');
try {
  if (user.role === 'member') throw new Error('Only moderators and admins can write news.');
  if (id) {
    const { item } = await api('news/item?id=' + id);
    fillForm(form, item);
    $('publish').checked = item.published_at !== null;
    $('heading').textContent = 'Edit story';
    $('actions').append(deleteButton('Delete story', async () => { await api('admin/news/delete', { id }); location.href = '/admin.html#news'; }));
  }
  handleForm(form, 'admin/news', (reply) => { location.href = '/news.html?id=' + reply.id; }, () => ({ id }));
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
