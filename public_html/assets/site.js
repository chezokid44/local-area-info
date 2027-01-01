// Shared by every page: talks to the PHP API, draws the header and footer, and runs forms.

export async function api(path, data) {
  let response;
  try {
    response = await fetch('/api/' + path, data === undefined ? {} : {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(data),
    });
  } catch {
    throw new Error('We could not reach the site. Check your connection and try again.');
  }
  const body = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw Object.assign(new Error(body.error || 'Something went wrong. Please try again.'), { field: body.field, status: response.status });
  }
  return body;
}

/** Make an element. Text is always set as text, never as HTML. */
export function el(tag, props = {}, ...children) {
  const node = document.createElement(tag);
  for (const [key, value] of Object.entries(props)) {
    if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
    else if (key in node && key !== 'list') node[key] = value;
    else node.setAttribute(key, value);
  }
  node.append(...children.filter((child) => child !== null && child !== undefined));
  return node;
}

export function notice(box, text, kind = '') {
  box.className = 'notice ' + kind;
  box.textContent = text;
  box.hidden = !text;
}

function clearErrors(form) {
  form.querySelectorAll('.error').forEach((node) => node.remove());
  form.querySelectorAll('[aria-invalid]').forEach((input) => {
    input.removeAttribute('aria-invalid');
    input.removeAttribute('aria-describedby');
  });
}

function showError(form, box, error) {
  const input = error.field && form.elements[error.field];
  if (!input) return notice(box, error.message, 'bad');
  const message = el('span', { className: 'error', id: 'error-' + error.field }, error.message);
  input.after(message);
  input.setAttribute('aria-invalid', 'true');
  input.setAttribute('aria-describedby', message.id);
  input.focus();
}

/** Send a form to the API. `done` receives the reply; `extra` adds values to what is sent. */
export function handleForm(form, path, done, extra = () => ({})) {
  const box = form.querySelector('.notice') ?? form.appendChild(el('p', { hidden: true }));
  box.setAttribute('role', 'status');
  form.noValidate = true;
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    clearErrors(form);
    notice(box, '');
    const data = {};
    for (const input of form.elements) {
      if (input.name) data[input.name] = input.type === 'checkbox' ? input.checked : input.value;
    }
    const button = form.querySelector('button[type=submit]');
    button.disabled = true;
    try {
      const reply = await api(path, { ...data, ...extra() });
      if (reply.message) notice(box, reply.message, 'good');
      done?.(reply);
    } catch (error) {
      showError(form, box, error);
    } finally {
      button.disabled = false;
    }
  });
}

const sections = [['News', '/news.html'], ['Events', '/events.html'], ['Businesses', '/businesses.html'], ['Gallery', '/gallery.html'], ['Forum', '/forum.html']];

function drawFrame(site) {
  const user = site.user;
  const todo = site.waiting + site.reports + site.messages;
  const logout = async (event) => {
    event.preventDefault();
    await api('logout', {}).catch(() => {});
    location.href = '/';
  };
  const nav = el('nav', { id: 'menu', ariaLabel: 'Main' },
    ...sections.map(([name, href]) => el('a', { href }, name)),
    ...(user
      ? [
          user.role !== 'member' ? el('a', { href: '/admin.html' }, todo ? `Admin (${todo})` : 'Admin') : null,
          el('a', { href: '/account.html' }, user.username),
          el('a', { href: '/', onclick: logout }, 'Log out'),
        ]
      : [el('a', { href: '/login.html' }, 'Log in'), el('a', { href: '/signup.html', className: 'button' }, 'Sign up')]));
  const menu = el('button', { type: 'button', className: 'menu plain small', ariaExpanded: 'false', onclick: () => {
    menu.ariaExpanded = String(nav.classList.toggle('open'));
  } }, 'Menu');
  menu.setAttribute('aria-controls', 'menu');
  nav.addEventListener('click', () => { nav.classList.remove('open'); menu.ariaExpanded = 'false'; });
  document.querySelector('.top').replaceChildren(el('div', { className: 'wrap' }, el('a', { href: '/', className: 'brand' }, site.site_name), menu, nav));

  document.querySelector('.foot').replaceChildren(el('div', { className: 'wrap' },
    el('a', { href: '/', className: 'brand' }, site.site_name),
    el('p', {}, 'A community website for Cheslyn Hay and Great Wyrley, South Staffordshire.'),
    el('nav', { ariaLabel: 'About this site' }, el('a', { href: '/rules.html' }, 'House rules'), el('a', { href: '/privacy.html' }, 'Privacy'), el('a', { href: '/contact.html' }, 'Contact us'))));

  document.querySelectorAll('[data-site]').forEach((node) => { node.textContent = site[node.dataset.site] || node.textContent; });
  document.querySelectorAll('[data-for]').forEach((node) => { node.hidden = (node.dataset.for === 'member') !== Boolean(user); });
  document.title = document.title.replace('Cheslyn Hay & Great Wyrley', site.site_name);
}

/** Send people who aren't logged in to the login page, and bring them back afterwards. */
export async function needLogin() {
  const { user } = await site;
  if (!user) {
    location.replace('/login.html?next=' + encodeURIComponent(location.pathname + location.search));
    return new Promise(() => {});
  }
  return user;
}

const fallback = { radius_miles: 10, waiting: 0, reports: 0, messages: 0, operator_name: '', site_name: 'Cheslyn Hay & Great Wyrley', tagline: '', contact_email: '', registration_open: true, user: null };

/** The site's details and who is logged in. Other scripts can await this. */
export const site = api('site').catch(() => fallback).then((data) => { drawFrame(data); return data; });
