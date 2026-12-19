/* ============================================================
   Brightpolicy — insurance-quotes offer, main.js
   Contents:
   1. Small helpers
   2. Smooth scrolling (data-scroll buttons and #anchors)
   3. Header burger menu
   4. Star ratings (progressive enhancement)
   5. FAQ accordion
   6. Quote cards: choose + details modal + toast
   7. Thank-you page personalization
   8. Lead form: three steps with progress, validation,
      phone mask, review screen and submit
   9. submitLead — the single integration point
   ============================================================ */
(function () {
  'use strict';

  /* 1. Small helpers ------------------------------------------ */
  var qs = function (sel, root) { return (root || document).querySelector(sel); };
  var qsa = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function fmtMoney(value) { return '$' + Math.round(value).toLocaleString('en-US'); }

  /* Macro values arrive on <body data-subid data-token>. In previews the
     tracker does not substitute macros, so any value containing "{" counts
     as empty (see conventions). */
  function macroVal(name) {
    var v = document.body.getAttribute('data-' + name) || '';
    return v.indexOf('{') !== -1 ? '' : v;
  }

  /* 2. Smooth scrolling -----------------------------------------
     The tracker injects a <base> tag, so plain "#id" hrefs would
     navigate instead of scrolling. Header navigation uses buttons
     with data-scroll; footer #anchors are intercepted here. */
  function scrollToSection(id) {
    var target = id ? document.getElementById(id) : null;
    if (!target) { return; }
    target.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' });
  }

  qsa('[data-scroll]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      scrollToSection(btn.getAttribute('data-scroll'));
      closeMenu();
    });
  });

  qsa('a[href^="#"]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      var id = link.getAttribute('href').slice(1);
      if (!id || !document.getElementById(id)) { return; }
      event.preventDefault();
      scrollToSection(id);
    });
  });

  /* 3. Header burger menu -------------------------------------- */
  var burger = qs('.burger');
  var menu = qs('#mobile-menu');

  function closeMenu() {
    if (!menu || menu.hidden) { return; }
    menu.hidden = true;
    if (burger) { burger.setAttribute('aria-expanded', 'false'); }
  }

  if (burger && menu) {
    burger.addEventListener('click', function () {
      var open = menu.hidden;
      menu.hidden = !open;
      burger.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') { closeMenu(); }
    });
  }

  /* 4. Star ratings ---------------------------------------------- */
  qsa('.stars').forEach(function (box) {
    var rowHtml = '<span class="star-row">' +
      '<svg width="18" height="18" aria-hidden="true"><use href="#i-star"/></svg>'.repeat(5) +
      '</span>';
    box.insertAdjacentHTML('afterbegin', rowHtml);
    var fill = qs('.stars-fill', box);
    if (fill) { fill.insertAdjacentHTML('afterbegin', rowHtml); }
  });

  /* 5. FAQ accordion ---------------------------------------------- */
  qsa('.acc-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var open = btn.getAttribute('aria-expanded') === 'true';
      var panel = document.getElementById(btn.getAttribute('aria-controls'));
      btn.setAttribute('aria-expanded', open ? 'false' : 'true');
      if (panel) { panel.hidden = open; }
    });
  });

  /* 6. Quote cards, modal, toast ---------------------------------- */
  var toast = qs('#toast');
  var toastTimer = null;

  function showToast(message) {
    if (!toast) { return; }
    toast.textContent = message;
    toast.hidden = false;
    if (toastTimer) { window.clearTimeout(toastTimer); }
    toastTimer = window.setTimeout(function () { toast.hidden = true; }, 3200);
  }

  var chosenCompany = '';

  function chooseCompany(name) {
    chosenCompany = name || '';
    qsa('.quote-card').forEach(function (card) {
      var isIt = card.getAttribute('data-company') === chosenCompany;
      card.classList.toggle('selected', isIt);
      var btn = qs('[data-choose]', card);
      if (btn) { btn.setAttribute('aria-pressed', isIt ? 'true' : 'false'); }
    });
    var reviewCompany = qs('#r-company');
    if (reviewCompany) { reviewCompany.textContent = chosenCompany || 'Not chosen yet'; }
    if (chosenCompany) {
      showToast(chosenCompany + ' selected — finish the form to get your quotes');
    }
  }

  qsa('[data-choose]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var card = btn.closest('.quote-card');
      chooseCompany(card ? card.getAttribute('data-company') : '');
      scrollToSection('get-quotes');
      var zip = qs('#f-zip');
      if (zip) { zip.focus({ preventScroll: true }); }
    });
  });

  /* Modal with per-company detail blocks (content lives in the HTML). */
  var modal = qs('#quote-modal');
  var backdrop = qs('#modal-backdrop');
  var lastFocused = null;

  function openModal(company) {
    if (!modal || !backdrop) { return; }
    lastFocused = document.activeElement;
    qsa('.modal-detail', modal).forEach(function (block) {
      block.hidden = block.getAttribute('data-detail') !== company;
    });
    var title = qs('#modal-title');
    if (title) { title.textContent = (company || 'Quote') + ' — details'; }
    modal.hidden = false;
    backdrop.hidden = false;
    document.body.style.overflow = 'hidden';
    var closeBtn = qs('[data-modal-close]', modal);
    if (closeBtn) { closeBtn.focus(); }
  }

  function closeModal() {
    if (!modal || modal.hidden) { return; }
    modal.hidden = true;
    backdrop.hidden = true;
    document.body.style.overflow = '';
    if (lastFocused && lastFocused.focus) { lastFocused.focus(); }
  }

  qsa('[data-details]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      openModal(btn.getAttribute('data-details'));
    });
  });
  qsa('[data-modal-close]').forEach(function (btn) {
    btn.addEventListener('click', closeModal);
  });
  if (backdrop) { backdrop.addEventListener('click', closeModal); }
  var modalChoose = qs('[data-modal-choose]');
  if (modalChoose) {
    modalChoose.addEventListener('click', function () {
      var visible = qs('.modal-detail:not([hidden])', modal);
      chooseCompany(visible ? visible.getAttribute('data-detail') : '');
      closeModal();
      scrollToSection('get-quotes');
    });
  }
  document.addEventListener('keydown', function (event) {
    if (modal && !modal.hidden && event.key === 'Escape') { closeModal(); }
    if (modal && !modal.hidden && event.key === 'Tab') {
      var focusables = qsa('button, a[href]', modal).filter(function (el) { return !el.disabled; });
      if (!focusables.length) { return; }
      var first = focusables[0];
      var last = focusables[focusables.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    }
  });

  /* 7. Thank-you page personalization --------------------------------
     Runs before the form guard below, because thanks.html has no form. */
  var thanksLead = qs('#thanks-lead');
  if (thanksLead) {
    var saved = null;
    try { saved = window.localStorage.getItem('brightpolicy_lead'); } catch (e) { saved = null; }
    if (saved) {
      try {
        var lead = JSON.parse(saved);
        var carrier = lead.company ? lead.company : 'the carrier you picked';
        var channel = lead.email ? 'We have also emailed a copy of your request to ' + lead.email + '.' : '';
        thanksLead.textContent = 'We have sent your request to ' + carrier + '. ' +
          'A licensed agent is already reviewing your details and will call you from (877) 555-0137 with final, bindable rates. ' + channel;
      } catch (e) { /* keep the default copy */ }
    }
  }

  /* 8. Lead form: three steps -------------------------------------- */
  var form = qs('#lead-form');
  if (!form) { return; }

  var stepLabel = qs('#form-step-label');
  var barFill = qs('#form-bar-fill');
  var steps = qsa('.f-step', form);
  var current = 1;

  function showStep(n) {
    current = n;
    steps.forEach(function (fieldset) {
      fieldset.hidden = Number(fieldset.getAttribute('data-step')) !== n;
    });
    if (stepLabel) { stepLabel.textContent = 'Step ' + n + ' of 3'; }
    if (barFill) { barFill.style.width = (n / 3 * 100) + '%'; }
    var status = qs('#form-status');
    if (status) { status.hidden = true; }
  }

  /* Field helpers: error message + invalid class are paired through
     data-error-for attributes in the markup. */
  function setError(id, hasError) {
    var field = document.getElementById(id);
    var msg = qs('[data-error-for="' + id + '"]');
    if (field) { field.classList.toggle('invalid', hasError); }
    if (msg) { msg.hidden = !hasError; }
    return !hasError;
  }

  /* Clear an error as soon as the driver fixes the field. */
  qsa('input, select', form).forEach(function (field) {
    field.addEventListener('input', function () {
      field.classList.remove('invalid');
      var msg = qs('[data-error-for="' + field.id + '"]');
      if (msg) { msg.hidden = true; }
    });
    field.addEventListener('change', function () {
      field.classList.remove('invalid');
      var msg = qs('[data-error-for="' + field.id + '"]');
      if (msg) { msg.hidden = true; }
    });
  });

  /* Phone input mask: keep 10 digits, display as (XXX) XXX-XXXX. */
  var phone = qs('#f-phone');
  if (phone) {
    phone.addEventListener('input', function () {
      var digits = phone.value.replace(/\D/g, '').slice(0, 10);
      var out = digits;
      if (digits.length > 6) {
        out = '(' + digits.slice(0, 3) + ') ' + digits.slice(3, 6) + '-' + digits.slice(6);
      } else if (digits.length > 3) {
        out = '(' + digits.slice(0, 3) + ') ' + digits.slice(3);
      } else if (digits.length > 0) {
        out = '(' + digits;
      }
      phone.value = out;
    });
  }

  /* Date of birth: 16 is the minimum age a carrier will quote. */
  var dob = qs('#f-dob');
  if (dob) {
    var max = new Date();
    max.setFullYear(max.getFullYear() - 16);
    dob.setAttribute('max', max.toISOString().slice(0, 10));
  }

  function ageFromDob(value) {
    var parts = value.split('-').map(Number);
    if (parts.length !== 3 || !parts[0] || !parts[1] || !parts[2]) { return null; }
    var birth = new Date(parts[0], parts[1] - 1, parts[2]);
    if (isNaN(birth.getTime())) { return null; }
    var today = new Date();
    var age = today.getFullYear() - birth.getFullYear();
    var monthDiff = today.getMonth() - birth.getMonth();
    if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birth.getDate())) { age--; }
    return age;
  }

  /* Per-step validators. Each returns true when the step may advance. */
  var stepValidators = {
    1: function () {
      var ok = true;
      var zip = qs('#f-zip');
      var car = qs('#f-car');
      var year = qs('#f-year');
      ok = setError('f-zip', !/^\d{5}$/.test(zip ? zip.value : '')) && ok;
      ok = setError('f-car', !car || !car.value) && ok;
      ok = setError('f-year', !year || !year.value) && ok;
      return ok;
    },
    2: function () {
      var ok = true;
      var name = qs('#f-name');
      var email = qs('#f-email');
      var dobValue = dob ? dob.value : '';
      var digits = phone ? phone.value.replace(/\D/g, '') : '';
      var age = ageFromDob(dobValue);
      ok = setError('f-name', !name || name.value.trim().length < 2) && ok;
      ok = setError('f-dob', age === null || age < 16 || age > 100) && ok;
      ok = setError('f-phone', digits.length !== 10) && ok;
      ok = setError('f-email', !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email ? email.value.trim() : '')) && ok;
      return ok;
    },
    3: function () {
      var consent = qs('#f-consent');
      return setError('f-consent', !consent || !consent.checked);
    }
  };

  /* Fill the step-3 review list from the state of steps 1 and 2. */
  function fillReview() {
    var map = {
      'r-zip': qs('#f-zip') ? qs('#f-zip').value : '-',
      'r-vehicle': qs('#f-car') ? qs('#f-car').value : '-',
      'r-year': qs('#f-year') ? qs('#f-year').value : '-',
      'r-name': qs('#f-name') ? qs('#f-name').value.trim() : '-',
      'r-dob': dob ? dob.value : '-',
      'r-phone': phone ? phone.value : '-',
      'r-email': qs('#f-email') ? qs('#f-email').value.trim() : '-',
      'r-company': chosenCompany || 'Not chosen yet'
    };
    Object.keys(map).forEach(function (id) {
      var el = document.getElementById(id);
      if (el) { el.textContent = map[id] || '-'; }
    });
  }

  qsa('[data-form-next]', form).forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (!stepValidators[current]()) { return; }
      if (current === 2) { fillReview(); }
      showStep(Math.min(3, current + 1));
      var firstInput = qs('.f-step:not([hidden]) input, .f-step:not([hidden]) select', form);
      if (firstInput) { firstInput.focus({ preventScroll: true }); }
    });
  });

  qsa('[data-form-back]', form).forEach(function (btn) {
    btn.addEventListener('click', function () {
      showStep(Math.max(1, current - 1));
    });
  });

  /* Submit: Enter in any field and the confirm button both land here.
     The page never navigates by itself — submitLead hands over to
     thanks.html when the (simulated) send completes. */
  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (current < 3) {
      if (!stepValidators[current]()) { return; }
      if (current === 2) { fillReview(); }
      showStep(current + 1);
      return;
    }
    if (!stepValidators[3]()) { return; }
    if (!stepValidators[1]() || !stepValidators[2]()) {
      showStep(1);
      return;
    }

    var status = qs('#form-status');
    if (status) { status.hidden = false; }
    qsa('button', form).forEach(function (b) { b.disabled = true; });

    var payload = {
      zip: qs('#f-zip') ? qs('#f-zip').value : '',
      car: qs('#f-car') ? qs('#f-car').value : '',
      year: qs('#f-year') ? qs('#f-year').value : '',
      name: qs('#f-name') ? qs('#f-name').value.trim() : '',
      dob: dob ? dob.value : '',
      phone: phone ? phone.value : '',
      email: qs('#f-email') ? qs('#f-email').value.trim() : '',
      company: chosenCompany,
      subid: macroVal('subid'),
      token: macroVal('token')
    };

    submitLead(payload, function () {
      try {
        window.localStorage.setItem('brightpolicy_lead', JSON.stringify(payload));
      } catch (e) { /* private mode: proceed without persistence */ }
      window.location.href = form.getAttribute('data-thanks') || 'thanks.html';
    });
  });

  /* 9. submitLead — single integration point ------------------------
     Connect a CRM, affiliate network or order.php here. The template
     itself does not talk to any server: validate, then call done()
     and the visitor is redirected to thanks.html, where the tracker
     recognizes the page name and records the Lead. */
  function submitLead(payload, done) {
    /* Placeholder transport: replace with a real request, e.g.
       fetch('order.php', { method: 'POST', body: JSON.stringify(payload) })
         .then(function () { done(); }); */
    window.setTimeout(done, 700);
  }
})();
