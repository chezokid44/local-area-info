// Adding and changing events.
import { api, handleForm, needLogin } from './site.js';
import { $, deleteButton, fillForm, problem, query } from './content.js';

const user = await needLogin();
const id = Number(query.get('id')) || 0;
const form = $('form');
const showUntil = () => { $('until').hidden = $('repeats').value === 'no'; };
try {
  if (user.role !== 'member') $('approval').hidden = true;
  if (id) {
    const { item } = await api('events/item?id=' + id);
    fillForm(form, { ...item, starts_at: item.starts_at.slice(0, 16).replace(' ', 'T'), ends_at: item.ends_at.slice(0, 16).replace(' ', 'T') });
    $('heading').textContent = 'Edit event';
    $('approval').textContent = 'If you change an event, it comes off the calendar until the change has been approved.';
    $('actions').append(deleteButton('Delete event', async () => { await api('events/delete', { id }); location.href = '/events.html'; }));
  }
  showUntil();
  $('repeats').addEventListener('change', showUntil);
  // Most events end the same day, so start the end time off two hours later.
  $('starts_at').addEventListener('change', () => {
    if ($('starts_at').value && !$('ends_at').value) {
      $('ends_at').value = new Date(Date.parse($('starts_at').value + 'Z') + 7200000).toISOString().slice(0, 16);
    }
  });
  handleForm(form, 'events', (reply) => {
    form.querySelectorAll('button').forEach((button) => { button.hidden = true; });
    setTimeout(() => { location.href = '/events.html?id=' + reply.id; }, 1800);
  }, () => ({ id }));
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
