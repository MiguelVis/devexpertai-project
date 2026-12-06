/* Placeholder home (feature ui-login; replaced by ui-dashboard). auth.js has already run the
   data-require-session guard, so a session exists unless the browser is navigating to login. */
(function () {
  'use strict';

  const target = document.getElementById('home-user');
  const session = window.HM.auth.getSession();
  if (!target || session === null) {
    return;
  }
  const name = (session.user.first_name + ' ' + session.user.last_names).trim();
  target.textContent = 'Sesión iniciada como ' + name + '.';
})();
