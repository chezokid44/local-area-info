// The sign-up, login, password and account pages.
import { api, el, handleForm, needLogin, notice, site } from './site.js';
import { eventDate, statusTag } from './content.js';

const form = document.querySelector('form');
const box = document.querySelector('.panel > .notice');
const token = location.hash.slice(1);
if (token) history.replaceState(null, '', location.pathname); // Keep the one-time code out of the address bar.

const closing = document.getElementById('close-account');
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
  login: () => handleForm(form, 'login', () => {
    // Only go on to a page of this site, never to an address someone put in a link.
    const next = new URL(new URLSearchParams(location.search).get('next') ?? '/', location.origin);
    location.href = next.origin === location.origin ? next.pathname + next.search : '/';
  }),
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
    const user = await needLogin();
    for (const key of ['username', 'email']) document.getElementById('my-' + key).textContent = user[key];
    handleForm(form, 'password', () => form.reset());
    document.getElementById('close-open').addEventListener('click', (event) => {
      event.target.hidden = true;
      closing.hidden = false;
      closing.elements.password.focus();
    });
    handleForm(closing, 'account/delete', () => {
      closing.querySelector('button').hidden = true;
      setTimeout(() => { location.href = '/'; }, 2500);
    });
    const [{ events }, { businesses, claims }, { photos }] = await Promise.all([api('events/mine'), api('businesses/mine'), api('photos/mine')]);
    const fill = (id, rows, empty) => document.getElementById(id).replaceChildren(...(rows.length ? rows : [el('li', { className: 'hint' }, empty)]));
    fill('my-events', events.map((event) => el('li', {},
      el('a', { href: `/events.html?id=${event.id}` }, event.title), ' ', statusTag(event.status),
      el('span', { className: 'hint' }, eventDate(event.starts_at) + (event.repeats === 'no' ? '' : ', repeats')))), 'You have not added any events.');
    fill('my-photos', photos.map((photo) => el('li', {}, el('a', { href: `/gallery.html?id=${photo.id}` }, photo.title), ' ', statusTag(photo.status))), 'You have not shared any photos.');
    fill('my-businesses', [
      ...businesses.map((business) => el('li', {}, el('a', { href: `/businesses.html?id=${business.id}` }, business.name), ' ', statusTag(business.status), el('span', { className: 'hint' }, business.town))),
      ...claims.map((claim) => el('li', {}, el('a', { href: `/businesses.html?id=${claim.id}` }, claim.name), ' ',
        el('span', { className: 'hint' }, claim.status === 'pending' ? 'Your claim is being checked' : 'Your claim was turned down'))),
    ], 'You do not look after any listings.');
  },
};
pages[document.body.dataset.page]();
