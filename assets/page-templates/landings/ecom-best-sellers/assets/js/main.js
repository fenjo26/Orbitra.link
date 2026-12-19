/* ============================================================
   BestPick Weekly - landing behaviour
   Sections: helpers, header nav, smooth scroll, search filter,
   accordion, newsletter signup
   ============================================================ */
(function () {
  'use strict';

  /* ---- 1. Helpers ------------------------------------------ */
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

  /* The tracker injects a <base> tag, so "#id" clicks would reload the
     page. Intercept every in-page anchor and scroll instead. */
  function bindSmoothScroll() {
    $$('a[data-scroll]').forEach(function (link) {
      link.addEventListener('click', function (event) {
        var target = document.getElementById(link.getAttribute('href').slice(1));
        if (!target) { return; }
        event.preventDefault();
        closeNav();
        var top = target.getBoundingClientRect().top + window.pageYOffset - 76;
        window.scrollTo({ top: top, behavior: 'smooth' });
        target.setAttribute('tabindex', '-1');
        target.focus({ preventScroll: true });
      });
    });
  }

  /* ---- 2. Mobile navigation --------------------------------- */
  var burger = $('#burger');
  var nav = $('#site-nav');
  function closeNav() {
    if (nav && nav.classList.contains('is-open')) {
      nav.classList.remove('is-open');
      burger.setAttribute('aria-expanded', 'false');
      burger.setAttribute('aria-label', 'Open menu');
    }
  }
  if (burger && nav) {
    burger.addEventListener('click', function () {
      var open = nav.classList.toggle('is-open');
      burger.setAttribute('aria-expanded', open ? 'true' : 'false');
      burger.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') { closeNav(); }
    });
    document.addEventListener('click', function (event) {
      if (!nav.contains(event.target) && event.target !== burger && !burger.contains(event.target)) {
        closeNav();
      }
    });
  }

  /* ---- 3. Search filter over picks and deals ----------------- */
  var searchInput = $('#site-search');
  var noMatches = $('#no-matches');
  if (searchInput && noMatches) {
    searchInput.addEventListener('input', function () {
      var query = searchInput.value.trim().toLowerCase();
      var visible = 0;
      $$('.pick-card').forEach(function (card) {
        var name = card.getAttribute('data-name') || '';
        var show = !query || name.indexOf(query) !== -1;
        card.hidden = !show;
        if (show) { visible++; }
      });
      if (query) {
        $$('.deal-card').forEach(function (card) {
          var name = (card.querySelector('h3') || {}).textContent || '';
          var show = name.toLowerCase().indexOf(query) !== -1;
          card.hidden = !show;
          if (show) { visible++; }
        });
      } else {
        $$('.deal-card').forEach(function (card) { card.hidden = false; });
      }
      noMatches.hidden = visible > 0;
    });
  }

  /* ---- 4. FAQ accordion -------------------------------------- */
  $$('.acc-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var expanded = btn.getAttribute('aria-expanded') === 'true';
      /* one open panel at a time keeps the list tidy */
      $$('.acc-btn').forEach(function (other) {
        other.setAttribute('aria-expanded', 'false');
        var panel = document.getElementById(other.getAttribute('aria-controls'));
        if (panel) { panel.hidden = true; }
      });
      if (!expanded) {
        btn.setAttribute('aria-expanded', 'true');
        var panel = document.getElementById(btn.getAttribute('aria-controls'));
        if (panel) { panel.hidden = false; }
      }
    });
  });

  /* ---- 5. Newsletter signup ----------------------------------
     Landings must not contain a <form>: the tracker's browser pixel
     fires a Lead on every submit event. Validation runs on click and
     on Enter, the success note appears in place. */
  var emailInput = $('#newsletter-email');
  var emailBtn = $('#newsletter-btn');
  var emailHint = $('#newsletter-hint');
  function setEmailHint(text, state) {
    emailHint.textContent = text;
    emailHint.classList.toggle('is-error', state === 'error');
    emailHint.classList.toggle('is-ok', state === 'ok');
  }
  function subscribe() {
    if (!emailInput || !emailHint) { return; }
    var value = emailInput.value.trim();
    if (value === '') {
      setEmailHint('Enter your email address to subscribe.', 'error');
      emailInput.focus();
      return;
    }
    /* simple RFC-style check: local part, @, domain with a dot inside */
    var basic = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value);
    if (!basic) {
      setEmailHint('That address looks incomplete. Check it, for instance name@yourmail.com.', 'error');
      emailInput.focus();
      return;
    }
    setEmailHint('Done. The next Friday issue is headed to ' + value + '.', 'ok');
    emailInput.value = '';
  }
  if (emailBtn && emailInput) {
    emailBtn.addEventListener('click', subscribe);
    emailInput.addEventListener('keydown', function (event) {
      if (event.key === 'Enter') {
        event.preventDefault();
        subscribe();
      }
    });
    emailInput.addEventListener('input', function () {
      if (emailHint.classList.contains('is-error')) { setEmailHint('', null); }
    });
  }

  /* ---- 6. Init ------------------------------------------------ */
  bindSmoothScroll();
})();
