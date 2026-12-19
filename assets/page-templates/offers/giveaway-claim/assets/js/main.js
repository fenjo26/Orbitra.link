/* ============================================================
   PrizeSpring — Prize Claim (offer)
   1. Helpers, guarded storage, tracker macro values
   2. Anchor scrolling (the tracker injects a <base> tag)
   3. Burger menu on narrow screens
   4. Reservation countdown to the end of the local day
   5. Prize gallery selection
   6. Three-step claim form: navigation, validation, phone mask
   7. Form submission: submitLead, then thanks.html
   8. Thanks page: entrant number
   ============================================================ */

(function () {
  'use strict';

  /* 1. Helpers ------------------------------------------------------------- */

  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

  var body = document.body;
  var page = body.getAttribute('data-page') || '';
  var motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');

  function prefersReducedMotion() {
    return motionQuery.matches;
  }

  /* localStorage is a nice-to-have (file:// previews can block it) */
  function storeGet(key) {
    try { return window.localStorage.getItem(key); } catch (err) { return null; }
  }

  function storeSet(key, value) {
    try { window.localStorage.setItem(key, value); } catch (err) { /* ignore */ }
  }

  /* The tracker replaces macros by substring search; in a preview the
     literal text stays, so any value containing a brace counts as empty. */
  function macroValue(raw) {
    if (!raw || String(raw).indexOf('{') !== -1) { return ''; }
    return String(raw);
  }

  /* 2. Anchor scrolling ------------------------------------------------------ */

  function scrollToTarget(sel) {
    var target = document.getElementById(String(sel).slice(1));
    if (!target) { return false; }
    target.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'start' });
    return true;
  }

  $$('a[data-scroll], a[href^="#"]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      var sel = link.getAttribute('data-scroll') || link.getAttribute('href');
      if (!scrollToTarget(sel)) { return; }
      event.preventDefault();
    });
  });

  /* 3. Burger menu on narrow screens ----------------------------------------------- */

  var navToggle = $('.nav-toggle');
  var siteNav = document.getElementById('site-nav');

  if (navToggle && siteNav) {
    navToggle.addEventListener('click', function () {
      var open = siteNav.classList.toggle('is-open');
      navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      navToggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    });
    siteNav.addEventListener('click', function (event) {
      if (event.target.closest('a')) {
        siteNav.classList.remove('is-open');
        navToggle.setAttribute('aria-expanded', 'false');
        navToggle.setAttribute('aria-label', 'Open menu');
      }
    });
  }

  /* 4. FAQ accordion ----------------------------------------------------------- */

  $$('.faq-item').forEach(function (item) {
    var btn = $('.faq-item__btn', item);
    var panel = $('.faq-item__panel', item);
    if (!btn || !panel) { return; }
    btn.addEventListener('click', function () {
      var open = item.classList.toggle('is-open');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      panel.setAttribute('aria-hidden', open ? 'false' : 'true');
    });
  });

  /* 5. Reservation countdown ------------------------------------------------------
     Real deadline: the end of the local day. The timestamp is stored in
     localStorage and survives reloads; once it has passed, the next end of
     day is computed and stored.                                              */

  var DEADLINE_KEY = 'prizespring_deadline';
  var clockEl = $('#countdown-clock');

  function endOfDay(now) {
    var d = new Date(now);
    d.setHours(24, 0, 0, 0);
    return d.getTime();
  }

  function currentDeadline() {
    var stored = Number(storeGet(DEADLINE_KEY));
    if (isFinite(stored) && stored > Date.now()) { return stored; }
    var next = endOfDay(Date.now());
    storeSet(DEADLINE_KEY, String(next));
    return next;
  }

  function pad(n) {
    return (n < 10 ? '0' : '') + n;
  }

  function renderCountdown() {
    if (!clockEl) { return; }
    var left = currentDeadline() - Date.now();
    if (left < 0) { left = 0; }
    var h = Math.floor(left / 3600000);
    var m = Math.floor((left % 3600000) / 60000);
    var s = Math.floor((left % 60000) / 1000);
    clockEl.textContent = pad(h) + ':' + pad(m) + ':' + pad(s);
  }

  if (page === 'claim') {
    renderCountdown();
    window.setInterval(renderCountdown, 1000);
  }

  /* 6. Prize gallery selection -----------------------------------------------------
     The prize names live in the card markup; selection only moves the
     aria-pressed state and copies the chosen name into the hidden form
     field and the note under the gallery.                                    */

  var prizeInput = $('#prize-input');
  var prizeNote = $('#prize-note-name');
  var galleryCards = $$('.gallery-card');

  function selectPrize(card) {
    var name = card.getAttribute('data-prize');
    galleryCards.forEach(function (other) {
      other.classList.toggle('is-selected', other === card);
      other.setAttribute('aria-pressed', other === card ? 'true' : 'false');
    });
    if (prizeInput) { prizeInput.value = name; }
    if (prizeNote) { prizeNote.textContent = name; }
    storeSet('prizespring_prize', name);
  }

  galleryCards.forEach(function (card) {
    card.addEventListener('click', function () { selectPrize(card); });
  });

  /* 7. Three-step claim form ----------------------------------------------------------
     Step 1: name and email. Step 2: country, city, postal code, street.
     Step 3: phone with dial code and a live input mask, plus consent.
     Only the final step fires the form's real submit event.                      */

  var form = $('#claim-form');
  var steps = $$('.form-step', form || document);
  var progressBar = $('.progress', form || document);
  var progressItems = $$('.progress__steps li', form || document);
  var statusLine = $('#step-status');
  var currentStep = 0;

  var dialSelect = $('#dial-code');
  var phoneInput = $('#phone');

  function showStep(index) {
    currentStep = index;
    steps.forEach(function (step, i) {
      step.classList.toggle('is-active', i === index);
    });
    if (progressBar) { progressBar.setAttribute('data-step', String(index + 1)); }
    progressItems.forEach(function (li, i) {
      li.classList.toggle('is-active', i === index);
      li.classList.toggle('is-done', i < index);
    });
    if (statusLine) { statusLine.textContent = 'Step ' + (index + 1) + ' of 3: ' + steps[index].getAttribute('data-name'); }
    var focusTarget = $('input, select', steps[index]);
    if (focusTarget) { focusTarget.focus({ preventScroll: true }); }
    scrollToTarget('#claim');
  }

  /* --- validation helpers --- */

  function setError(fieldName, invalid) {
    var field = $('#field-' + fieldName);
    if (field) { field.classList.toggle('is-invalid', invalid); }
  }

  function validateStep(index) {
    var ok = true;

    function check(fieldName, valid) {
      setError(fieldName, !valid);
      if (!valid) { ok = false; }
    }

    if (index === 0) {
      var name = $('#name');
      var email = $('#email');
      check('name', !!name && name.value.trim().length >= 2);
      check('email', !!email && /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email.value.trim()));
    }

    if (index === 1) {
      var country = $('#country');
      var city = $('#city');
      var postal = $('#postal');
      var street = $('#street');
      check('country', !!country && country.value !== '');
      check('city', !!city && city.value.trim().length >= 2);
      check('postal', !!postal && /^[A-Za-z0-9][A-Za-z0-9 -]{2,9}$/.test(postal.value.trim()));
      check('street', !!street && street.value.trim().length >= 4);
    }

    if (index === 2) {
      var digits = phoneInput ? phoneInput.value.replace(/\D/g, '') : '';
      var consent = $('#consent');
      check('phone', digits.length >= 7 && digits.length <= 14);
      var consentField = $('#field-consent');
      if (consentField) { consentField.classList.toggle('is-invalid', !consent || !consent.checked); }
      if (!consent || !consent.checked) { ok = false; }
    }

    return ok;
  }

  /* --- phone input mask: digits only, grouped in threes --- */

  if (phoneInput) {
    phoneInput.addEventListener('input', function () {
      var digits = phoneInput.value.replace(/\D/g, '').slice(0, 14);
      var groups = digits.match(/.{1,3}/g) || [];
      phoneInput.value = groups.join(' ');
      setError('phone', false);
    });
  }

  /* clearing a field removes its error state */
  $$('#claim-form input, #claim-form select').forEach(function (input) {
    input.addEventListener('input', function () {
      var field = input.closest('.field');
      if (field) { field.classList.remove('is-invalid'); }
    });
    input.addEventListener('change', function () {
      var field = input.closest('.field');
      if (field) { field.classList.remove('is-invalid'); }
    });
  });

  /* --- step navigation --- */

  $$('.form-step', form || document).forEach(function (step, index) {
    var nextBtn = $('[data-next]', step);
    var backBtn = $('[data-back]', step);
    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        if (validateStep(index)) { showStep(index + 1); }
      });
    }
    if (backBtn) {
      backBtn.addEventListener('click', function () { showStep(index - 1); });
    }
    /* Enter inside a step advances it; the last step uses the real submit */
    step.addEventListener('keydown', function (event) {
      if (event.key !== 'Enter' || event.target === form) { return; }
      if (event.target.tagName !== 'INPUT' && event.target.tagName !== 'SELECT') { return; }
      event.preventDefault();
      if (nextBtn) { nextBtn.click(); }
    });
  });

  /* 7b. Submission -----------------------------------------------------------------
     Single integration point: submitLead connects the funnel to a CRM,
     an affiliate network or an order.php script. The template ships with a
     local stub; replace the body of the function below when wiring a real
     backend. The form itself fires a genuine submit event, which the
     tracker's browser pixel listens for.                                          */

  function submitLead(payload, done) {
    /* Connect your CRM / network / order.php here. The stub simply waits
       a moment and reports success so the funnel keeps working offline. */
    window.setTimeout(function () { done({ ok: true }); }, 700);
  }

  if (form) {
    form.addEventListener('submit', function (event) {
      event.preventDefault();

      var allValid = validateStep(0) && validateStep(1) && validateStep(2);
      if (!allValid) {
        /* jump back to the first step that still has errors */
        for (var i = 0; i < 3; i += 1) {
          if (!validateStep(i)) { showStep(i); break; }
        }
        var status = $('#form-status');
        if (status) {
          status.textContent = 'Some fields still need attention.';
          status.className = 'form-status is-error';
        }
        return;
      }

      var submitBtn = $('#submit-btn');
      if (submitBtn) { submitBtn.disabled = true; }
      var status = $('#form-status');
      if (status) {
        status.textContent = 'Securing your prize, one moment.';
        status.className = 'form-status is-ok';
      }

      var payload = {
        subid: macroValue(body.getAttribute('data-subid')),
        token: macroValue(body.getAttribute('data-token')),
        prize: prizeInput ? prizeInput.value : '',
        name: ($('#name') || {}).value || '',
        email: ($('#email') || {}).value || '',
        country: ($('#country') || {}).value || '',
        city: ($('#city') || {}).value || '',
        postal: ($('#postal') || {}).value || '',
        street: ($('#street') || {}).value || '',
        phone: ((dialSelect || {}).value || '') + ' ' + (($('#phone') || {}).value || '')
      };

      storeSet('prizespring_entry', 'PS-' + new Date().getFullYear() + '-' + String(Math.floor(100000 + Math.random() * 900000)));

      submitLead(payload, function () {
        window.location.href = 'thanks.html';
      });
    });
  }

  if (steps.length) { showStep(0); }

  /* 8. Thanks page: entrant number ---------------------------------------------------- */

  if (page === 'thanks') {
    var entryEl = $('#entry-number');
    var stored = storeGet('prizespring_entry');
    if (!stored) {
      stored = 'PS-' + new Date().getFullYear() + '-' + String(Math.floor(100000 + Math.random() * 900000));
      storeSet('prizespring_entry', stored);
    }
    if (entryEl) { entryEl.textContent = stored; }
  }
})();
