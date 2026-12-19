/* ============================================================
   PrizeSpring — Giveaway Game (landing)
   1. Small helpers
   2. Anchor scrolling (the tracker injects a <base> tag, so
      plain #links would navigate; we intercept them)
   3. Burger menu on narrow screens
   4. FAQ accordion
   5. Gift box game: pick, open animation, result reveal
   6. Confetti (canvas, up to 3 seconds, skipped when the
      visitor prefers reduced motion)
   ============================================================ */

(function () {
  'use strict';

  /* 1. Helpers ------------------------------------------------------------- */

  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

  var motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');

  function prefersReducedMotion() {
    return motionQuery.matches;
  }

  /* 2. Anchor scrolling ----------------------------------------------------- */
  /* The tracker injects <base>, so href="#id" would reload the page.
     Every in-page link is intercepted and scrolled smoothly instead.
     Links that jump forward past their target carry a data-scroll
     attribute with a file+fragment href as the no-JS fallback.        */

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

  /* 3. Burger menu on narrow screens ------------------------------------------ */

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

  /* 4. FAQ accordion --------------------------------------------------------- */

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

  /* 5. Gift box game ---------------------------------------------------------- */
  /* Each box button reveals its own result panel that already sits in the
     HTML (all prize copy lives in the markup, not in JS data).               */

  var boxesWrap = $('.boxes');
  var boxes = $$('.box', boxesWrap || document);
  var wins = $$('.prize-win');
  var confettiCanvas = $('.confetti');
  var revealTimer = null;
  var currentBox = null;

  function resetGame() {
    if (revealTimer) { window.clearTimeout(revealTimer); revealTimer = null; }
    stopConfetti();
    wins.forEach(function (panel) { panel.classList.remove('is-visible'); });
    boxes.forEach(function (box) {
      box.classList.remove('is-shaking', 'is-opening');
      box.disabled = false;
      box.setAttribute('aria-expanded', 'false');
    });
    if (boxesWrap) { boxesWrap.classList.remove('is-done'); }
    currentBox = null;
  }

  function openBox(box) {
    if (currentBox === box) { return; }
    resetGame();
    currentBox = box;
    box.setAttribute('aria-expanded', 'true');

    var winPanel = document.getElementById(box.getAttribute('aria-controls'));
    if (!winPanel) { return; }

    if (prefersReducedMotion()) {
      box.disabled = true;
      if (boxesWrap) { boxesWrap.classList.add('is-done'); }
      winPanel.classList.add('is-visible');
      var claim = $('.btn--gold', winPanel);
      if (claim) { claim.focus({ preventScroll: true }); }
      return;
    }

    box.classList.add('is-shaking');
    revealTimer = window.setTimeout(function () {
      box.classList.remove('is-shaking');
      box.classList.add('is-opening');
      box.disabled = true;
      if (boxesWrap) { boxesWrap.classList.add('is-done'); }
      revealTimer = window.setTimeout(function () {
        winPanel.classList.add('is-visible');
        startConfetti();
        var claim = $('.btn--gold', winPanel);
        if (claim) { claim.focus({ preventScroll: true }); }
      }, 520);
    }, 680);
  }

  boxes.forEach(function (box) {
    box.addEventListener('click', function () { openBox(box); });
  });

  $$('[data-reset-game]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      resetGame();
      var firstBox = boxes[0];
      if (firstBox) { firstBox.focus({ preventScroll: true }); }
    });
  });

  /* 6. Confetti ----------------------------------------------------------------- */
  /* A single canvas over the game section; particles fly for at most
     three seconds, then the canvas is cleared and the loop stops.
     Not started at all when the visitor prefers reduced motion.               */

  var confettiCtx = confettiCanvas ? confettiCanvas.getContext('2d') : null;
  var confettiParticles = [];
  var confettiStart = 0;
  var confettiRunning = false;
  var confettiColors = ['#ffcf65', '#f5b62e', '#8b5cf6', '#b9a2ff', '#ffffff', '#ff8fab'];

  function sizeConfettiCanvas() {
    if (!confettiCanvas) { return; }
    var ratio = window.devicePixelRatio || 1;
    var rect = confettiCanvas.getBoundingClientRect();
    confettiCanvas.width = Math.round(rect.width * ratio);
    confettiCanvas.height = Math.round(rect.height * ratio);
    if (confettiCtx) { confettiCtx.setTransform(ratio, 0, 0, ratio, 0, 0); }
  }

  function spawnConfetti() {
    var rect = confettiCanvas.getBoundingClientRect();
    confettiParticles = [];
    for (var i = 0; i < 130; i += 1) {
      confettiParticles.push({
        x: rect.width * (0.15 + Math.random() * 0.7),
        y: rect.height * 0.32 + Math.random() * 40,
        vx: (Math.random() - 0.5) * 220,
        vy: -180 - Math.random() * 220,
        size: 5 + Math.random() * 7,
        color: confettiColors[Math.floor(Math.random() * confettiColors.length)],
        spin: Math.random() * Math.PI,
        vspin: (Math.random() - 0.5) * 10
      });
    }
  }

  function confettiFrame(now) {
    if (!confettiCtx) { return; }
    var rect = confettiCanvas.getBoundingClientRect();
    confettiCtx.clearRect(0, 0, rect.width, rect.height);
    var alive = false;
    confettiParticles.forEach(function (p) {
      p.vy += 620 / 60;
      p.x += p.vx / 60;
      p.y += p.vy / 60;
      p.spin += p.vspin / 60;
      if (p.y < rect.height + 30) { alive = true; }
      confettiCtx.save();
      confettiCtx.translate(p.x, p.y);
      confettiCtx.rotate(p.spin);
      confettiCtx.fillStyle = p.color;
      confettiCtx.fillRect(-p.size / 2, -p.size / 2, p.size, p.size * 0.62);
      confettiCtx.restore();
    });
    if (!alive || now - confettiStart > 3000) { stopConfetti(); return; }
    window.requestAnimationFrame(confettiFrame);
  }

  function startConfetti() {
    if (!confettiCanvas || !confettiCtx || prefersReducedMotion() || confettiRunning) { return; }
    sizeConfettiCanvas();
    spawnConfetti();
    confettiStart = performance.now();
    confettiRunning = true;
    window.requestAnimationFrame(confettiFrame);
  }

  function stopConfetti() {
    confettiRunning = false;
    confettiParticles = [];
    if (confettiCtx && confettiCanvas) {
      confettiCtx.clearRect(0, 0, confettiCanvas.width, confettiCanvas.height);
    }
  }

  window.addEventListener('resize', function () {
    if (confettiRunning) { sizeConfettiCanvas(); }
  });
})();
