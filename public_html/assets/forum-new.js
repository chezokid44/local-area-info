// Starting a forum topic.
import { api, handleForm, needLogin } from './site.js';
import { $, fillSelect, problem, query } from './content.js';

await needLogin();
try {
  const { categories } = await api('forum');
  fillSelect($('category_id'), categories.map((section) => [String(section.id), section.name]), 'Choose one');
  $('category_id').value = query.get('category') ?? '';
  handleForm($('form'), 'forum/topics', (reply) => { location.href = '/forum.html?topic=' + reply.id; });
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
