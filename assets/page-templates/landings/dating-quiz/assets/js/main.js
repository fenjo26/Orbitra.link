/* Heartlane landing: quiz engine, navigation, accordion, modal, toast.
   The tracker replaces {subid}/{token} server-side; here we only read the
   data attributes on <body> and treat any value containing "{" as empty. */

(function () {
  'use strict';

  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---- Toast ---------------------------------------------------------- */
  var toastEl = $('#toast');
  var toastTimer = null;
  function toast(message) {
    if (!toastEl) { return; }
    toastEl.textContent = message;
    toastEl.hidden = false;
    if (toastTimer) { window.clearTimeout(toastTimer); }
    toastTimer = window.setTimeout(function () { toastEl.hidden = true; }, 2600);
  }

  /* ---- Header: burger menu -------------------------------------------- */
  var burger = $('#burger');
  var mobileNav = $('#mobile-nav');
  if (burger && mobileNav) {
    burger.addEventListener('click', function () {
      var open = mobileNav.hidden;
      mobileNav.hidden = !open;
      burger.setAttribute('aria-expanded', open ? 'true' : 'false');
      burger.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    });
  }

  /* ---- Smooth scrolling for anchors (the tracker injects a <base> tag) -- */
  function scrollToSection(id) {
    var target = id ? document.getElementById(id) : null;
    if (!target) { return; }
    target.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'start' });
    if (mobileNav && !mobileNav.hidden) {
      mobileNav.hidden = true;
      burger.setAttribute('aria-expanded', 'false');
    }
  }
  $$('[data-scroll]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      var id = (link.getAttribute('href') || '').replace(/^#/, '');
      if (!document.getElementById(id)) { return; }
      event.preventDefault();
      scrollToSection(id);
    });
  });
  $$('[data-scroll-to]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      scrollToSection(btn.getAttribute('data-scroll-to'));
    });
  });

  /* ---- FAQ accordion ---------------------------------------------------- */
  $$('.faq-q').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var panel = document.getElementById(btn.getAttribute('aria-controls'));
      var open = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', open ? 'false' : 'true');
      if (panel) { panel.hidden = open; }
    });
  });

  /* ---- Safety guidelines modal ------------------------------------------ */
  var modal = $('#safety-modal');
  var modalClose = null;
  function openModal() {
    if (!modal) { return; }
    modal.hidden = false;
    document.body.style.overflow = 'hidden';
    modalClose = $('.modal-close', modal);
    if (modalClose) { modalClose.focus(); }
    document.addEventListener('keydown', trapFocus);
  }
  function closeModal() {
    if (!modal || modal.hidden) { return; }
    modal.hidden = true;
    document.body.style.overflow = '';
    document.removeEventListener('keydown', trapFocus);
    var opener = $('#safety-open');
    if (opener) { opener.focus(); }
  }
  function trapFocus(event) {
    if (event.key === 'Escape') { closeModal(); return; }
    if (event.key !== 'Tab') { return; }
    var focusable = $$('button, a[href]', modal).filter(function (el) { return !el.disabled; });
    if (!focusable.length) { return; }
    var first = focusable[0];
    var last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
  }
  var safetyOpen = $('#safety-open');
  if (safetyOpen) { safetyOpen.addEventListener('click', openModal); }
  if (modal) {
    $$('[data-modal-close]', modal).forEach(function (el) {
      el.addEventListener('click', closeModal);
    });
  }

  /* ---- Quiz engine ------------------------------------------------------- */
  /* Buckets the answers feed into; the highest one decides the outcome. */
  var score = { warmth: 0, adventure: 0, sincerity: 0 };
  var answers = {};
  var outcomes = {
    warmth: {
      name: 'The Warm Traditionalist',
      desc: 'You date with intent: cosy places, real conversations and someone worth slowing down for. Small rituals beat grand gestures every time.',
      matches: [
        { img: 'assets/img/match-a1.webp', alt: 'Woman in a beige trench coat wearing sunglasses', name: 'Amaya', age: 31, km: 3, status: 'online now' },
        { img: 'assets/img/match-a2.webp', alt: 'Man in sunglasses smiling at sunset', name: 'Dev', age: 34, km: 6, status: 'online today' },
        { img: 'assets/img/match-a3.webp', alt: 'Woman laughing in warm side light', name: 'Lena', age: 29, km: 4, status: 'online now' }
      ]
    },
    adventure: {
      name: 'The Spontaneous Explorer',
      desc: 'Chemistry, for you, starts with a shared adrenaline hit: road trips, new neighbourhoods and plans made at midnight that somehow all work out.',
      matches: [
        { img: 'assets/img/match-b1.webp', alt: 'Smiling young man in a checked shirt', name: 'Marco', age: 28, km: 7, status: 'online now' },
        { img: 'assets/img/match-b2.webp', alt: 'Woman in a denim jacket smiling at night', name: 'Zoe', age: 26, km: 5, status: 'online today' },
        { img: 'assets/img/match-b3.webp', alt: 'Man smiling beside warm evening lights', name: 'Theo', age: 30, km: 9, status: 'online now' }
      ]
    },
    sincerity: {
      name: 'The Deep-Dive Homebody',
      desc: 'You open up slowly and completely. The right person gets your full attention, your cooking, and the playlists nobody else gets to hear.',
      matches: [
        { img: 'assets/img/match-c1.webp', alt: 'Black-and-white portrait of a woman in a headscarf', name: 'Salma', age: 33, km: 4, status: 'online now' },
        { img: 'assets/img/match-c2.webp', alt: 'Smiling man in dark sunglasses', name: 'Victor', age: 44, km: 8, status: 'online today' },
        { img: 'assets/img/match-c3.webp', alt: 'Close-up of a laughing woman with auburn hair', name: 'Ruby', age: 27, km: 2, status: 'online now' }
      ]
    }
  };
  /* Points each answer adds to the buckets. */
  var scoring = {
    q1: { coffee: { warmth: 2 }, roadtrip: { adventure: 2 }, cooking: { sincerity: 2 }, hiking: { adventure: 2 } },
    q2: { bold: { adventure: 2 }, weird: { warmth: 1, adventure: 1 }, shared: { sincerity: 2 }, humour: { warmth: 2 } },
    q4: { talks: { sincerity: 2 }, hobbies: { warmth: 1, adventure: 1 }, drive: { adventure: 2 }, fun: { warmth: 2 } },
    q5: { daily: { warmth: 1 }, few: { adventure: 1 }, slow: { sincerity: 1 }, open: { warmth: 1, sincerity: 1 } }
  };

  var shell = $('#quiz-shell');
  if (!shell) { return; }
  var screens = { q1: $('#quiz-q1'), q2: $('#quiz-q2'), q3: $('#quiz-q3'), q4: $('#quiz-q4'), q5: $('#quiz-q5'), analyse: $('#quiz-analysing'), result: $('#quiz-result') };
  var order = ['q1', 'q2', 'q3', 'q4', 'q5'];
  var step = 0;               /* index in `order` */
  var progressLabel = $('#quiz-progress-label');
  var progressBar = $('#quiz-bar');
  var backBtn = $('#quiz-back');
  var ageInput = $('#quiz-age');
  var ageOut = $('#quiz-age-out');
  var analyseTimers = [];

  function showScreen(key) {
    $$('.quiz-screen', shell).forEach(function (el) { el.classList.remove('is-active'); });
    screens[key].classList.add('is-active');
    if (key === 'analyse' || key === 'result') {
      shell.setAttribute('data-state', key);
      shell.removeAttribute('data-step');
    } else {
      shell.setAttribute('data-state', 'questions');
      shell.setAttribute('data-step', String(step + 1));
    }
    if (progressBar) { progressBar.setAttribute('aria-valuenow', String((step + 1) * 20)); }
    if (backBtn) { backBtn.hidden = (step === 0 || key === 'analyse' || key === 'result'); }
    if (progressLabel) {
      if (key === 'analyse') { progressLabel.textContent = 'Crunching your answers'; }
      else if (key === 'result') { progressLabel.textContent = 'Your result is ready'; }
      else { progressLabel.textContent = 'Question ' + (step + 1) + ' of 5'; }
    }
  }

  function clearAnalyseTimers() {
    analyseTimers.forEach(function (t) { window.clearTimeout(t); });
    analyseTimers = [];
  }

  function pick(outcomeKey) {
    var outcome = outcomes[outcomeKey];
    var age = ageInput ? parseInt(ageInput.value, 10) : 27;
    var shift = Math.round((age - 27) / 6);
    $('#quiz-style-name').textContent = outcome.name;
    $('#quiz-style-desc').textContent = outcome.desc;
    outcome.matches.forEach(function (m, i) {
      var shownAge = Math.min(60, Math.max(18, m.age + shift));
      var img = $('#quiz-match-img-' + (i + 1));
      img.src = m.img;
      img.alt = m.alt;
      $('#quiz-match-name-' + (i + 1)).textContent = m.name + ', ' + shownAge;
      $('#quiz-match-sub-' + (i + 1)).textContent = m.km + ' km away - ' + m.status;
    });
  }

  function runAnalysis() {
    showScreen('analyse');
    /* Decide the outcome from the answers: highest bucket wins;
       ties resolve in this order. */
    var winner = 'warmth';
    if (score.adventure > score[winner]) { winner = 'adventure'; }
    if (score.sincerity > score[winner]) { winner = 'sincerity'; }
    pick(winner);
    var lines = ['an-1', 'an-2', 'an-3'];
    lines.forEach(function (id) { $('#' + id).classList.remove('done'); });
    var pace = reducedMotion ? 120 : 650;
    lines.forEach(function (id, i) {
      analyseTimers.push(window.setTimeout(function () {
        $('#' + id).classList.add('done');
      }, pace * (i + 1)));
    });
    analyseTimers.push(window.setTimeout(function () {
      showScreen('result');
    }, pace * 4));
  }

  function applyValue(key, value) {
    answers[key] = value;
    if (key === 'q3') { return; }                        /* slider adds its own points below */
    var add = scoring[key] && scoring[key][value];
    if (add) { Object.keys(add).forEach(function (bucket) { score[bucket] += add[bucket]; }); }
    if (key === 'q3') { /* handled inline */ }
  }

  function ageBucketPoints(age) {
    if (age < 26) { score.adventure += 1; }
    else if (age < 40) { score.warmth += 1; }
    else { score.sincerity += 1; }
  }

  function selectOption(screenEl, chosen) {
    $$('.quiz-photo, .quiz-chip', screenEl).forEach(function (btn) {
      btn.classList.toggle('is-selected', btn === chosen);
    });
  }

  /* Question screens: photo cards and chips advance on click. */
  order.forEach(function (key, index) {
    var screenEl = screens[key];
    var kind = screenEl.getAttribute('data-kind');
    if (kind === 'slider') { return; }
    $$('.quiz-photo, .quiz-chip', screenEl).forEach(function (btn) {
      btn.addEventListener('click', function () {
        selectOption(screenEl, btn);
        applyValue(key, btn.getAttribute('data-value'));
        step = index + 1;
        analyseTimers.push(window.setTimeout(function () {
          if (step >= order.length) { runAnalysis(); }  /* age points were added at the slider step */
          else { showScreen(order[step]); }
        }, reducedMotion ? 0 : 280));
      });
    });
  });

  /* Age slider screen: the button advances. */
  if (ageInput) {
    ageInput.addEventListener('input', function () {
      if (ageOut) { ageOut.textContent = ageInput.value; }
    });
  }
  var ageNext = $('#quiz-age-next');
  if (ageNext) {
    ageNext.addEventListener('click', function () {
      applyValue('q3', 'age-' + ageInput.value);
      ageBucketPoints(parseInt(ageInput.value, 10) || 27);
      answers.q3 = parseInt(ageInput.value, 10);
      step = 3;
      showScreen(order[step]);
    });
  }

  /* Back: undo the points the current (not yet answered) step would add and
     replay the previous step's answer instead. We simply recompute from scratch. */
  function recompute() {
    score = { warmth: 0, adventure: 0, sincerity: 0 };
    order.forEach(function (key) {
      var value = answers[key];
      if (value === undefined) { return; }
      if (key === 'q3') { ageBucketPoints(parseInt(value, 10) || 27); }
      else {
        var add = scoring[key] && scoring[key][value];
        if (add) { Object.keys(add).forEach(function (bucket) { score[bucket] += add[bucket]; }); }
      }
    });
  }

  if (backBtn) {
    backBtn.addEventListener('click', function () {
      clearAnalyseTimers();
      delete answers[order[step]];
      recompute();
      step = Math.max(0, step - 1);
      showScreen(order[step]);
      var key = order[step];
      var value = answers[key];
      if (value !== undefined) {
        if (key === 'q3') { ageInput.value = value; if (ageOut) { ageOut.textContent = value; } }
        else {
          var target = $$('.quiz-photo, .quiz-chip', screens[key]).filter(function (b) {
            return b.getAttribute('data-value') === value;
          })[0];
          if (target) { selectOption(screens[key], target); }
        }
      }
    });
  }

  var retake = $('#quiz-retake');
  if (retake) {
    retake.addEventListener('click', function () {
      clearAnalyseTimers();
      answers = {};
      score = { warmth: 0, adventure: 0, sincerity: 0 };
      step = 0;
      $$('.quiz-photo, .quiz-chip', shell).forEach(function (btn) { btn.classList.remove('is-selected'); });
      if (ageInput) { ageInput.value = 27; if (ageOut) { ageOut.textContent = '27'; } }
      showScreen('q1');
      toast('Quiz restarted - pick whatever feels right.');
      var quiz = $('#quiz');
      if (quiz) { quiz.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth' }); }
    });
  }

  showScreen('q1');

  /* ---- Footer year --------------------------------------------------- */
  var yearEl = $('#footer-year');
  if (yearEl) { yearEl.textContent = String(new Date().getFullYear()); }
})();
