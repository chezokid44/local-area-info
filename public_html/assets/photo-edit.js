// Sharing a photo, and changing the words on one.
import { api, el, handleForm, needLogin } from './site.js';
import { $, deleteButton, fillForm, photoUrl, pictureInput, problem, query } from './content.js';

const user = await needLogin();
const id = Number(query.get('id')) || 0;
const form = $('form');
try {
  const picture = pictureInput($('file'), $('preview'));
  if (user.role !== 'member' || id) $('approval').hidden = true;
  if (id) {
    const { item } = await api('photos/item?id=' + id);
    fillForm(form, item);
    $('heading').textContent = 'Edit photo';
    $('choose').hidden = true;
    $('allowed').hidden = true;
    $('preview').replaceChildren(el('img', { src: photoUrl(id, true), alt: '' }));
    $('actions').append(deleteButton('Delete photo', async () => { await api('photos/delete', { id }); location.href = '/gallery.html'; }));
  }
  handleForm(form, 'photos', (reply) => {
    form.querySelectorAll('button').forEach((button) => { button.hidden = true; });
    setTimeout(() => { location.href = '/gallery.html?id=' + reply.id; }, 1800);
  }, () => (id ? { id } : { image: picture() }));
} catch (error) {
  problem($('view'), error);
}
$('view').hidden = false;
