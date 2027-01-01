// Adding and changing business listings.
import { api, handleForm, needLogin } from './site.js';
import { $, deleteButton, fillForm, fillSelect, problem, query } from './content.js';

const user = await needLogin();
const staff = user.role !== 'member';
const id = Number(query.get('id')) || 0;
const form = $('form');
try {
  const options = await api('businesses/options');
  fillSelect($('category'), options.categories, 'Choose one');
  fillSelect($('town'), options.towns, 'Choose the nearest');
  $('radius').textContent = options.radius;
  $('staff').hidden = !staff;
  $('mine-row').hidden = Boolean(id);
  $('approval').hidden = staff || Boolean(id);
  if (id) {
    const { item } = await api('businesses/item?id=' + id);
    fillForm(form, item);
    $('heading').textContent = 'Edit listing';
    $('actions').append(deleteButton('Delete listing', async () => { await api('businesses/delete', { id }); location.href = '/businesses.html'; }));
  }
  handleForm(form, 'businesses', (reply) => {
    form.querySelectorAll('button').forEach((button) => { button.hidden = true; });
    setTimeout(() => { location.href = '/businesses.html?id=' + reply.id; }, 1800);
  }, () => ({ id }));
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
