// The sign-up, login, password and account pages.
import { api, handleForm, notice, site } from './site.js';

const form = document.querySelector('form');
const box = document.querySelector('.panel > .notice');
const token = location.hash.slice(1);
if (token) history.replaceState(null, '', location.pathname); // Keep the one-time code out of the address bar.

const finish = (reply) => { // Swap the form for the message that says what happens next.
  form.hidden = true;
  notice(box, reply.message, 'good');
  box.tabIndex = -1;
  box.focus();
};

const pages = {
  signup: () => {
    handleForm(form, 'register', finish);
    site.then((data) => {
      if (!data.registration_open) {
        form.hidden = true;
        notice(box, 'New sign-ups are closed at the moment. Please try again later.');
      }
    });
  },
  login: () => handleForm(form, 'login', () => { location.href = '/'; }),
  forgot: () => handleForm(form, 'forgot', finish),
  reset: () => {
    if (!token) {
      form.hidden = true;
      return notice(box, 'This link is not complete. Open the link in your email again, or ask for a new one.', 'bad');
    }
    handleForm(form, 'reset', finish, () => ({ token }));
  },
  verify: async () => {
    try {
      const reply = await api('verify', { token });
      notice(box, reply.message, 'good');
    } catch (error) {
      notice(box, error.status === 410 ? error.message + ' Log in and we will send you a new one.' : error.message, 'bad');
    }
  },
  account: async () => {
    const { user } = await site;
    if (!user) return location.replace('/login.html');
    for (const key of ['username', 'email']) document.getElementById('my-' + key).textContent = user[key];
    handleForm(form, 'password', () => form.reset());
  },
};
pages[document.body.dataset.page]();
