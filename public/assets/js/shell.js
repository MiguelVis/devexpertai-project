/* App shell: top bar and side menu of every guarded page (feature ui-app-shell; see
   ARCHITECTURE.md Frontend). Classic script loaded with defer after auth.js, extends window.HM:
     HM.shell.fullName(first, last)  trimmed non-empty parts joined by one space
     HM.shell.initials(first, last)  first letter of each name, upper-cased; '?' if both are empty
     HM.shell.init(doc)              fills the user, marks the active item, wires the mobile menu;
                                     wires the logout item ([data-action="logout"]) to HM.auth.logout();
                                     returns {open, close, isOpen}, or null without a session or menu
   The user comes from HM.auth.getSession() only. Text goes in with textContent. This file never
   touches storage, the API, or any logging: logout itself lives in auth.js. */
(function () {
  'use strict';

  const HM = window.HM || (window.HM = {});

  function part(value) {
    return typeof value === 'string' ? value.trim() : '';
  }

  function fullName(first, last) {
    return [part(first), part(last)].filter(function (p) { return p !== ''; }).join(' ');
  }

  function firstLetter(value) {
    const word = part(value).split(/\s+/)[0];
    const letters = Array.from(word);
    return letters.length > 0 ? letters[0].toUpperCase() : '';
  }

  function initials(first, last) {
    const letters = firstLetter(first) + firstLetter(last);
    return letters === '' ? '?' : letters;
  }

  function each(list, fn) {
    for (let i = 0; i < list.length; i++) {
      fn(list[i]);
    }
  }

  function init(doc) {
    const sidebar = doc.getElementById('hm-sidebar');
    const session = HM.auth && typeof HM.auth.getSession === 'function' ? HM.auth.getSession() : null;
    if (sidebar === null || session === null) {
      return null;
    }

    const user = session.user;
    const name = fullName(user.first_name, user.last_names);
    const letters = initials(user.first_name, user.last_names);
    each(doc.querySelectorAll('[data-shell-name]'), function (el) { el.textContent = name; });
    each(doc.querySelectorAll('[data-shell-initials]'), function (el) { el.textContent = letters; });

    const page = doc.body ? doc.body.getAttribute('data-page') : null;
    each(doc.querySelectorAll('[data-nav]'), function (link) {
      if (page !== null && page !== '' && link.getAttribute('data-nav') === page) {
        link.setAttribute('aria-current', 'page');
      } else {
        link.removeAttribute('aria-current');
      }
    });

    const overlay = doc.getElementById('hm-overlay');
    const toggle = doc.getElementById('hm-menu-toggle');
    const closers = doc.querySelectorAll('[data-shell-close]');
    let closeButton = null;
    each(closers, function (el) {
      if (closeButton === null && String(el.tagName).toUpperCase() === 'BUTTON') {
        closeButton = el;
      }
    });

    function isOpen() {
      return sidebar.classList.contains('hm-open');
    }

    function open() {
      sidebar.classList.add('hm-open');
      if (overlay !== null) {
        overlay.classList.add('hm-open');
      }
      if (toggle !== null) {
        toggle.setAttribute('aria-expanded', 'true');
      }
      if (closeButton !== null) {
        closeButton.focus();
      }
    }

    function close() {
      if (!isOpen()) {
        return;
      }
      sidebar.classList.remove('hm-open');
      if (overlay !== null) {
        overlay.classList.remove('hm-open');
      }
      if (toggle !== null) {
        toggle.setAttribute('aria-expanded', 'false');
        toggle.focus();
      }
    }

    if (toggle !== null) {
      toggle.addEventListener('click', function () {
        if (isOpen()) {
          close();
        } else {
          open();
        }
      });
    }
    each(closers, function (el) { el.addEventListener('click', close); });
    doc.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && isOpen()) {
        close();
      }
    });

    each(doc.querySelectorAll('[data-action="logout"]'), function (el) {
      el.addEventListener('click', function (event) {
        if (event && typeof event.preventDefault === 'function') {
          event.preventDefault();
        }
        if (HM.auth && typeof HM.auth.logout === 'function') {
          HM.auth.logout();
        }
      });
    });

    return { open: open, close: close, isOpen: isOpen };
  }

  HM.shell = { fullName: fullName, initials: initials, init: init };

  if (document.getElementById('hm-sidebar') !== null) {
    init(document);
  }
})();
