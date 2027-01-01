// The contact page.
import { handleForm, site } from './site.js';
import { $, query } from './content.js';

const form = $('form');
if ([...$('topic').options].some((option) => option.value === query.get('about'))) $('topic').value = query.get('about');
handleForm(form, 'contact', () => {
  for (const node of form.querySelectorAll('label, button')) node.hidden = true;
});
const { user, contact_email: email } = await site;
if (user) $('email').value = user.email;
if (email) {
  $('direct').hidden = false;
  $('address').textContent = email;
  $('address').href = 'mailto:' + email;
}
