/* ============================================================
   Brightpolicy — insurance-quiz landing, main.js
   Contents:
   1. Small helpers
   2. Smooth scrolling for in-page anchors
   3. Header burger menu
   4. Star ratings (progressive enhancement)
   5. FAQ accordion
   6. Savings quiz (built without a <form> — see conventions:
      the tracker's browser pixel fires a Lead on every submit
      event on landing pages, so every control is a plain
      button or a text input and nothing is ever "submitted")
   ============================================================ */
(function () {
  'use strict';

  /* 1. Small helpers ------------------------------------------ */
  var qs = function (sel, root) { return (root || document).querySelector(sel); };
  var qsa = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function fmtMoney(value) {
    return '$' + Math.round(value).toLocaleString('en-US');
  }

  /* 2. Smooth scrolling -----------------------------------------
     The tracker injects a <base> tag, so a plain "#id" href would
     navigate and reload the page. Header navigation therefore uses
     buttons with data-scroll="id"; footer links keep real "#id"
     hrefs, and JS intercepts those with preventDefault + scroll. */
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

  /* 4. Star ratings --------------------------------------------
     Each .stars element carries data-stars="4.8" and a .stars-fill
     width class in the HTML. JS only paints the two 5-star rows
     (gray base row plus gold overlay row). */
  qsa('.stars').forEach(function (box) {
    var rowHtml = '<span class="star-row">' +
      '<svg width="18" height="18" aria-hidden="true"><use href="#i-star"/></svg>'.repeat(5) +
      '</span>';
    box.insertAdjacentHTML('afterbegin', rowHtml);
    var fill = qs('.stars-fill', box);
    if (fill) { fill.insertAdjacentHTML('afterbegin', rowHtml); }
  });

  /* 5. FAQ accordion -------------------------------------------- */
  qsa('.acc-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var open = btn.getAttribute('aria-expanded') === 'true';
      var panel = document.getElementById(btn.getAttribute('aria-controls'));
      btn.setAttribute('aria-expanded', open ? 'false' : 'true');
      if (panel) { panel.hidden = open; }
    });
  });

  /* 6. Savings quiz ---------------------------------------------
     Savings model (documented so the numbers are auditable):
       1. Base annual premium by vehicle type, illustrative market
          averages for a mid-credit driver: sedan 1680, suv 1860,
          pickup 1940, ev 2080 (USD per year).
       2. Age factor: 18-24 1.42, 25-34 1.10, 35-44 1.00,
          45-54 0.95, 55-64 0.93, 65+ 1.04.
       3. Coverage factor: minimum 0.64, standard 1.00, full 1.36.
       4. Current-insurer overpay index: how far above the best
          market price the customer's current carrier typically
          sits for the same profile: Sentryline 1.06, Bluegate 1.11,
          Harborcrest 1.08, Cardinal Shield 1.14, Meridian 1.10,
          TrueRoad 1.16, not insured 1.00.
       5. currentAnnual = base * age * coverage * insurerIndex
          bestAnnual    = base * age * coverage * 0.82
                          (best network rate is about 18% lower)
          saving        = max(120, round((currentAnnual - bestAnnual) / 10) * 10)
       The three quote cards price the same bestAnnual profile:
       card 1 at the network-best rate, card 2 +7%, card 3 +13%. */
  var BASE_BY_CAR = { sedan: 1680, suv: 1860, pickup: 1940, ev: 2080 };
  var AGE_FACTOR = { '18-24': 1.42, '25-34': 1.1, '35-44': 1, '45-54': 0.95, '55-64': 0.93, '65+': 1.04 };
  var COVERAGE_FACTOR = { minimum: 0.64, standard: 1, full: 1.36 };
  var INSURER_INDEX = {
    'Sentryline Insurance': 1.06,
    'Bluegate Mutual': 1.11,
    'Harborcrest Insurance': 1.08,
    'Cardinal Shield': 1.14,
    'Meridian Assurance': 1.1,
    'TrueRoad Insurance': 1.16,
    'Not insured right now': 1
  };
  var CAR_LABELS = {
    sedan: 'Sedan or hatchback',
    suv: 'SUV or crossover',
    pickup: 'Pickup truck',
    ev: 'Electric or hybrid'
  };
  var COVERAGE_LABELS = { minimum: 'State minimum', standard: 'Standard', full: 'Full coverage' };

  var quizBody = qs('#quiz-body');
  if (!quizBody) { return; }

  var state = { zip: '', car: '', age: '', coverage: '', insurer: '' };
  var stepLabel = qs('#quiz-step-label');
  var barFill = qs('#quiz-bar-fill');
  var zipInput = qs('#quiz-zip');
  var zipError = qs('#quiz-zip-error');

  function showStep(name) {
    qsa('.q-step', quizBody).forEach(function (panel) {
      panel.hidden = panel.getAttribute('data-step') !== String(name);
    });
    if (name === 'result') {
      if (stepLabel) { stepLabel.textContent = 'Your estimate'; }
      if (barFill) { barFill.style.width = '100%'; }
    } else {
      var n = Number(name);
      if (stepLabel) { stepLabel.textContent = 'Step ' + n + ' of 5'; }
      if (barFill) { barFill.style.width = (n / 5 * 100) + '%'; }
    }
  }

  /* Radio-like groups: role="radio" buttons inside role="radiogroup".
     Selecting a card or chip enables that step's continue button. */
  qsa('[role="radiogroup"]', quizBody).forEach(function (group) {
    var stepPanel = group.closest('.q-step');
    var nextBtn = qs('[data-quiz-next], [data-quiz-result]', stepPanel);
    group.addEventListener('click', function (event) {
      var option = event.target.closest('[role="radio"]');
      if (!option) { return; }
      qsa('[role="radio"]', group).forEach(function (item) {
        item.setAttribute('aria-checked', item === option ? 'true' : 'false');
      });
      state[group.getAttribute('aria-label') === 'Driver age' ? 'age'
        : group.getAttribute('aria-label') === 'Vehicle type' ? 'car'
        : group.getAttribute('aria-label') === 'Coverage level' ? 'coverage'
        : 'insurer'] = option.getAttribute('data-value');
      if (nextBtn) { nextBtn.disabled = false; }
    });
  });

  /* ZIP step: digits only, exactly 5 required. */
  if (zipInput) {
    zipInput.addEventListener('input', function () {
      zipInput.value = zipInput.value.replace(/\D/g, '').slice(0, 5);
      zipInput.classList.remove('invalid');
      if (zipError) { zipError.hidden = true; }
    });
    zipInput.addEventListener('keydown', function (event) {
      if (event.key === 'Enter') {
        event.preventDefault();
        advanceFromZip();
      }
    });
  }

  function advanceFromZip() {
    var value = zipInput ? zipInput.value : '';
    if (!/^\d{5}$/.test(value)) {
      if (zipError) { zipError.hidden = false; }
      if (zipInput) { zipInput.classList.add('invalid'); zipInput.focus(); }
      return;
    }
    state.zip = value;
    showStep(2);
  }

  qsa('[data-quiz-next]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (btn.disabled) { return; }
      var step = Number(btn.closest('.q-step').getAttribute('data-step'));
      if (step === 1) { advanceFromZip(); return; } // ZIP must pass validation first
      showStep(step + 1);
    });
  });

  /* Result: fill the computed numbers and jump to the result panel. */
  var resultBtn = qs('[data-quiz-result]');
  if (resultBtn) {
    resultBtn.addEventListener('click', function () {
      if (resultBtn.disabled) { return; }

      var base = BASE_BY_CAR[state.car] || 1700;
      var ageFactor = AGE_FACTOR[state.age] || 1;
      var covFactor = COVERAGE_FACTOR[state.coverage] || 1;
      var insurerIndex = INSURER_INDEX[state.insurer] || 1;

      var currentAnnual = base * ageFactor * covFactor * insurerIndex;
      var bestAnnual = base * ageFactor * covFactor * 0.82;
      var saving = Math.max(120, Math.round((currentAnnual - bestAnnual) / 10) * 10);

      var setText = function (id, text) {
        var el = document.getElementById(id);
        if (el) { el.textContent = text; }
      };
      setText('res-saving', fmtMoney(saving));
      setText('res-current', fmtMoney(currentAnnual) + ' a year');
      setText('res-best', fmtMoney(bestAnnual) + ' a year');

      setText('q1-price', fmtMoney(bestAnnual / 12) + '/mo');
      setText('q1-year', fmtMoney(bestAnnual) + ' a year');
      setText('q2-price', fmtMoney(bestAnnual * 1.07 / 12) + '/mo');
      setText('q2-year', fmtMoney(bestAnnual * 1.07) + ' a year');
      setText('q3-price', fmtMoney(bestAnnual * 1.13 / 12) + '/mo');
      setText('q3-year', fmtMoney(bestAnnual * 1.13) + ' a year');

      var insuredByText = state.insurer === 'Not insured right now'
        ? 'not currently insured'
        : 'insured by ' + state.insurer;
      setText('res-profile', [
        state.zip,
        CAR_LABELS[state.car] || state.car,
        state.age,
        COVERAGE_LABELS[state.coverage] || state.coverage,
        insuredByText
      ].join(' \u00B7 '));

      showStep('result');
    });
  }

  /* Start over: clear the state and the controls. */
  var restart = qs('[data-quiz-restart]');
  if (restart) {
    restart.addEventListener('click', function () {
      state = { zip: '', car: '', age: '', coverage: '', insurer: '' };
      if (zipInput) { zipInput.value = ''; }
      qsa('[role="radio"]', quizBody).forEach(function (item) {
        item.setAttribute('aria-checked', 'false');
      });
      qsa('[data-quiz-next], [data-quiz-result]', quizBody).forEach(function (btn) {
        var stepPanel = btn.closest('.q-step');
        var hasGroup = qs('[role="radiogroup"]', stepPanel);
        btn.disabled = Boolean(hasGroup);
      });
      if (zipError) { zipError.hidden = true; }
      if (zipInput) { zipInput.classList.remove('invalid'); }
      showStep(1);
    });
  }

  showStep(1);
})();
