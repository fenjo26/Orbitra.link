/* Heartlane offer: profile data, likes, browse filters, profile page, sign-up.
   The tracker replaces {subid}/{token} server-side; here we only read the
   data attributes on <body> and treat any value containing "{" as empty.

   Single CRM/network integration point: submitLead() at the bottom. */

(function () {
  'use strict';

  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var SUBID = (document.body.getAttribute('data-subid') || '');
  var TOKEN = (document.body.getAttribute('data-token') || '');
  if (SUBID.indexOf('{') !== -1) { SUBID = ''; }
  if (TOKEN.indexOf('{') !== -1) { TOKEN = ''; }
  var PAGE = document.body.getAttribute('data-page') || '';

  /* ---- Member data used for dynamics (likes, browse, profile swap). -------
     The default profile (p01) is fully written in profile.html so the page
     reads as a finished page without JavaScript; this object is what the
     JS swaps in for every other profile id. */
  var INTENTS = { serious: 'Serious relationship', casual: 'Something casual', friends: 'New friends', open: 'Seeing where it goes' };
  var PROFILES = {
    p01: { name: 'Amara', age: 27, city: 'Riverton', km: 2, intent: 'serious', online: true, likes: 128,
      about: 'Full-time kindergarten teacher, part-time sunset chaser. My weekend playlist runs from Afrobeat to film scores, and my bag always carries an extra snack in case the walk goes long. I am at my best at an open-air concert or a farmers market on Saturday morning. Looking for someone easy to be quiet with and hard to say goodbye to.',
      tags: ['Live music', 'Long walks', 'Cooking', 'Photography', 'Board games', 'Podcasts'],
      looking: 'A serious relationship with someone aged 26 to 38 who lives within 15 km, does not mind an early start twice a month, and will split the dessert.' },
    p02: { name: 'Elena', age: 31, city: 'Maple Heights', km: 5, intent: 'open', online: true, likes: 96,
      about: 'Architect with a weakness for old cinemas and enormous breakfasts. I own more hats than is reasonable and I will absolutely stop to photograph a good door. Tell me the last thing that made you laugh out loud and we are already halfway there.',
      tags: ['Architecture', 'Cinema', 'Hats', 'Coffee', 'Museums', 'Cycling'],
      looking: 'Open to seeing where things go with someone nearby who can talk for hours and still be on time for dinner.' },
    p03: { name: 'Sarala', age: 54, city: 'Old Town', km: 8, intent: 'friends', online: true, likes: 74,
      about: 'Retired school principal, current choir alto and grandmother of two brilliant troublemakers. I believe tea fixes most problems and dancing fixes the rest. I would love a circle of new friends for markets, concerts and long Sunday lunches.',
      tags: ['Choir', 'Gardening', 'Tea', 'Dancing', 'Markets', 'Family'],
      looking: 'New friends in and around Old Town - walks, choir concerts, someone to learn bridge with.' },
    p04: { name: 'Mai', age: 28, city: 'Harbor East', km: 4, intent: 'serious', online: true, likes: 151,
      about: 'Pastry chef, which means I bring dessert to every gathering and judge no one for seconds. I read two books at once and finish neither. Happiest near water. My love language is feeding people until they surrender.',
      tags: ['Baking', 'Books', 'Sea', 'Cats', 'Film scores', 'Markets'],
      looking: 'A serious relationship with a kind, curious person within 15 km who does not mind flour on the counter.' },
    p05: { name: 'Rin', age: 26, city: 'Northgate', km: 11, intent: 'casual', online: true, likes: 88,
      about: 'Barista by day, retro-gaming champion by night. I know every late-night noodle place in Northgate and I am building a ranking nobody asked for. Easy-going, slightly competitive, terrible at mini golf and proud of it.',
      tags: ['Retro games', 'Coffee', 'Noodles', 'Vinyl', 'Badminton', 'Comedy nights'],
      looking: 'Something casual with someone close who is up for arcade nights, park walks and zero drama.' },
    p06: { name: 'Deepa', age: 45, city: 'Riverton', km: 6, intent: 'friends', online: true, likes: 63,
      about: 'Nurse, aunt to everyone, and the person who remembers your birthday. I laugh too loudly at my own jokes and my kitchen is a no-phones zone after eight. Looking for friends who take their weekends as seriously as I take my herbs.',
      tags: ['Cooking', 'Herbs', 'Salsa', 'Podcasts', 'Road trips', 'Charity runs'],
      looking: 'Warm, funny friends nearby for salsa classes, Sunday cooking and the occasional conspiracy about the weather.' },
    p07: { name: 'Nadia', age: 42, city: 'Greenfield', km: 14, intent: 'serious', online: true, likes: 59,
      about: 'I run a small plant nursery and my house looks like a jungle that pays rent. Divorced, co-parenting a wise teenager and a foolish dog. Weekends are for muddy boots and big lunches. Ready for something real and unhurried.',
      tags: ['Plants', 'Dogs', 'Hiking', 'Real books', 'Markets', 'Carpentry'],
      looking: 'A serious relationship with a grounded person 36-50 who likes dogs, silence and second breakfasts.' },
    p08: { name: 'Sofia', age: 24, city: 'Westbrook', km: 9, intent: 'open', online: true, likes: 172,
      about: 'Final-year design student with a carousel obsession and a camera roll full of strangers dogs. I collect fairground tickets and terrible pick-up lines, and I make a mean late-night pasta. Let us see where it goes.',
      tags: ['Design', 'Photography', 'Fairs', 'Pasta', 'Thrifting', 'Playlists'],
      looking: 'Open to whatever this becomes with someone fun within 15 km - fairs, thrift stores and bad karaoke welcome.' },
    p09: { name: 'Samuel', age: 30, city: 'Fairview', km: 7, intent: 'serious', online: true, likes: 81,
      about: 'Paramedic, so I am calm in a crisis and useless before ten cups of tea. I cook a serious Sunday roast and I am restoring my grandfathers bicycle one slow weekend at a time. Serious about kindness, unserious about karaoke.',
      tags: ['Cycling', 'Cooking', 'Vinyl', 'Chess', 'Volunteering', 'Camping'],
      looking: 'A serious relationship with someone warm and patient who lives near Fairview and likes slow Sunday mornings.' },
    p10: { name: 'Viktor', age: 34, city: 'Lakeview', km: 12, intent: 'open', online: true, likes: 118,
      about: 'Marine engineer, which is a fancy way of saying I fix enormous things and tell long stories about boats. Six months on, six months off - so I make the off-counts count. Ask me about the midnight sun and cancel your evening plans.',
      tags: ['Sailing', 'Woodwork', 'Sea', 'History', 'Darts', 'Road trips'],
      looking: 'Seeing where it goes with someone independent who fancies a person with stories and sawdust on the floor.' },
    p11: { name: 'Rajesh', age: 52, city: 'Old Town', km: 10, intent: 'friends', online: true, likes: 47,
      about: 'Physics teacher, twenty-nine years in and still surprised daily. I take more photos of birds than my phone can store and I write terrible puns on the board every Friday. New friends for walks, chess in the park and arguing about films.',
      tags: ['Birdwatching', 'Chess', 'Teaching', 'Classical music', 'Walking', 'Puzzles'],
      looking: 'Friendship first: walking group, chess partners and people who do not mind a good pun badly told.' },
    p12: { name: 'Arun', age: 29, city: 'Hillcrest', km: 3, intent: 'casual', online: true, likes: 134,
      about: 'Bike courier with a cycling-obsessed heart and an unreasonable number of helmets. I know every hill in Hillcrest by how much they hurt. Off the bike I am a film-trivia machine and a devoted dog uncle. Free most evenings after six.',
      tags: ['Cycling', 'Films', 'Dogs', 'Street food', 'Basketball', 'Comedy'],
      looking: 'Something easy and honest nearby - street food, pick-up basketball and seeing what sticks.' },
    p13: { name: 'Nico', age: 23, city: 'Harbor East', km: 6, intent: 'open', online: true, likes: 92,
      about: 'First-year nurse with questionable sleep patterns and excellent snacks. Weekend fisher, weekday daydreamer. I will teach you to gut a fish or lose to you at Mario Kart - fair warning, both are humbling.',
      tags: ['Fishing', 'Gaming', 'Nursing', 'Playlists', 'Running', 'Cooking'],
      looking: 'Open to meeting someone genuine nearby - low-key mornings, long walks, honest conversation.' },
    p14: { name: 'Omar', age: 26, city: 'Maple Heights', km: 13, intent: 'friends', online: true, likes: 105,
      about: 'Trainee mechanic, weekend footballer, expert at finding the best food truck in any city within one hour. I am building my first car with my dad and it is 80 percent arguments, 20 percent magic. New friends welcome.',
      tags: ['Football', 'Cars', 'Food trucks', 'Boxing', 'Drumming', 'Travel'],
      looking: 'Friends first - five-a-side, car shows and arguing about the best shawarma in Maple Heights.' },
    p15: { name: 'Kofi', age: 28, city: 'Riverton', km: 1, intent: 'serious', online: true, likes: 163,
      about: 'Graphic designer who takes fonts personally. I run along the river at dawn and draw strangers dogs in my sketchbook. Looking for my person: someone to cook badly with on weeknights and explore seriously on weekends.',
      tags: ['Design', 'Running', 'Drawing', 'Afrobeat', 'Cooking', 'Museums'],
      looking: 'A serious relationship with someone within 15 km who will judge my font choices and share the blanket.' },
    p16: { name: 'Dev', age: 27, city: 'Northgate', km: 8, intent: 'casual', online: true, likes: 77,
      about: 'Sound technician for local bands, which means loud nights and very quiet mornings. I make terrible puns at sound checks and perfect pancakes at midnight. Recent transplant to Northgate - show me your favourite corner of it.',
      tags: ['Music', 'Live gigs', 'Pancakes', 'Synths', 'Skating', 'Photography'],
      looking: 'Something casual and kind nearby - gigs, midnight pancakes and no pressure.' },
    p17: { name: 'Andrej', age: 31, city: 'Greenfield', km: 16, intent: 'open', online: true, likes: 69,
      about: 'Vineyard hand and amateur beekeeper, two jobs that are mostly patience. I own one good suit and eleven bad jumpers. My wine opinions are strong and my honey is stronger. Ask me anything except directions - I will get us lost charmfully.',
      tags: ['Wine', 'Bees', 'Gardening', 'Chess', 'Fishing', 'Old films'],
      looking: 'Seeing where it goes with someone who enjoys quiet places, long tables and stories with happy endings.' },
    p18: { name: 'Imran', age: 38, city: 'Fairview', km: 15, intent: 'serious', online: true, likes: 84,
      about: 'Restaurant owner, so I feed people professionally and worry about it personally. Widower, two years on, ready to laugh at dinner tables again. My daughter says I tell dad jokes in two languages. She is right on both counts.',
      tags: ['Cooking', 'Markets', 'Cricket', 'Poetry', 'Road trips', 'Calligraphy'],
      looking: 'A serious, honest relationship with someone 30-48 nearby who enjoys good food and gentle mornings.' }
  };
  var ORDER = ['p01', 'p02', 'p03', 'p04', 'p05', 'p06', 'p07', 'p08', 'p09', 'p10', 'p11', 'p12', 'p13', 'p14', 'p15', 'p16', 'p17', 'p18'];

  /* ---- Toast -------------------------------------------------------------- */
  var toastEl = $('#toast');
  var toastTimer = null;
  function toast(message) {
    if (!toastEl) { return; }
    toastEl.textContent = message;
    toastEl.hidden = false;
    if (toastTimer) { window.clearTimeout(toastTimer); }
    toastTimer = window.setTimeout(function () { toastEl.hidden = true; }, 2600);
  }

  /* ---- Header: burger + smooth anchors -------------------------------------- */
  var burger = $('#burger');
  var mobileNav = $('#mobile-nav');
  function closeMobileNav() {
    if (mobileNav && !mobileNav.hidden) {
      mobileNav.hidden = true;
      if (burger) { burger.setAttribute('aria-expanded', 'false'); }
    }
  }
  if (burger && mobileNav) {
    burger.addEventListener('click', function () {
      var open = mobileNav.hidden;
      mobileNav.hidden = !open;
      burger.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
  $$('[data-scroll]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      var id = (link.getAttribute('href') || '').replace(/^.*#/, '');
      var target = id ? document.getElementById(id) : null;
      if (!target) { return; }
      event.preventDefault();
      target.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'start' });
      closeMobileNav();
    });
  });

  /* ---- FAQ accordion ---------------------------------------------------------- */
  $$('.faq-q').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var panel = document.getElementById(btn.getAttribute('aria-controls'));
      var open = btn.getAttribute('aria-expanded') === 'true';
      btn.setAttribute('aria-expanded', open ? 'false' : 'true');
      if (panel) { panel.hidden = open; }
    });
  });

  /* ---- City chip (persisted preference) ---------------------------------------- */
  var citySelect = $('#city-select');
  if (citySelect) {
    var savedCity = null;
    try { savedCity = window.localStorage.getItem('heartlane_city'); } catch (e) { savedCity = null; }
    if (savedCity) {
      $$('option', citySelect).forEach(function (opt) {
        opt.selected = (opt.textContent === savedCity);
      });
    }
    citySelect.addEventListener('change', function () {
      try { window.localStorage.setItem('heartlane_city', citySelect.value); } catch (e) { /* private mode */ }
      toast('Showing people near ' + citySelect.value + '.');
    });
  }

  /* ---- Likes (free, persisted) ---------------------------------------------------- */
  var LIKES_KEY = 'heartlane_likes';
  function readLikes() {
    try { return JSON.parse(window.localStorage.getItem(LIKES_KEY) || '{}') || {}; } catch (e) { return {}; }
  }
  function writeLikes(map) {
    try { window.localStorage.setItem(LIKES_KEY, JSON.stringify(map)); } catch (e) { /* private mode */ }
  }
  function baseLikes(id) {
    /* never read the painted DOM: PROFILES is the source of truth */
    if (PROFILES[id]) { return PROFILES[id].likes; }
    var btn = $('.like-btn[data-id="' + id + '"] .like-count');
    return btn ? parseInt(btn.textContent, 10) || 0 : 0;
  }
  function paintLikes() {
    var liked = readLikes();
    $$('.like-btn').forEach(function (btn) {
      var id = btn.getAttribute('data-id');
      if (!id) { return; }
      var count = baseLikes(id) + (liked[id] ? 1 : 0);
      $$('.like-btn[data-id="' + id + '"] .like-count').forEach(function (el) { el.textContent = String(count); });
      $$('.like-btn[data-id="' + id + '"]').forEach(function (b) {
        b.classList.toggle('is-liked', !!liked[id]);
        b.setAttribute('aria-pressed', liked[id] ? 'true' : 'false');
      });
    });
  }
  $$('body').forEach(function () { /* no-op guard for very old browsers */ });
  document.addEventListener('click', function (event) {
    var btn = event.target.closest ? event.target.closest('.like-btn') : null;
    if (!btn) { return; }
    var id = btn.getAttribute('data-id');
    var name = (btn.getAttribute('aria-label') || 'Like').replace(/^Like\s*/, '') || 'this person';
    var liked = readLikes();
    if (liked[id]) { delete liked[id]; toast('Like removed.'); }
    else { liked[id] = true; toast('Liked ' + name + ' - we will let them know.'); }
    writeLikes(liked);
    paintLikes();
  });
  paintLikes();

  /* ---- Browse: filters and sorting ---------------------------------------------------- */
  var grid = $('#browse-grid');
  var filterBar = $('#filter-bar');
  if (grid && filterBar) {
    var cards = $$('.profile-card', grid);
    var countEl = $('#filter-count');
    var emptyEl = $('#empty-note');
    function applyFilters() {
      var age = $('#f-age').value;
      var km = $('#f-km').value;
      var intent = $('#f-intent').value;
      var sort = $('#f-sort').value;
      var visible = 0;
      cards.forEach(function (card) {
        var a = parseInt(card.getAttribute('data-age'), 10);
        var k = parseInt(card.getAttribute('data-km'), 10);
        var it = card.getAttribute('data-intent');
        var show = true;
        if (age !== 'any') {
          var parts = age.split('-');
          var lo = parseInt(parts[0], 10);
          var hi = parseInt(parts[1], 10);
          if (a < lo || a > hi) { show = false; }
        }
        if (show && km !== 'any' && k > parseInt(km, 10)) { show = false; }
        if (show && intent !== 'any' && it !== intent) { show = false; }
        card.hidden = !show;
        if (show) { visible++; }
      });
      var sorted = cards.slice().sort(function (x, y) {
        if (sort === 'distance') { return parseInt(x.getAttribute('data-km'), 10) - parseInt(y.getAttribute('data-km'), 10); }
        if (sort === 'age-asc') { return parseInt(x.getAttribute('data-age'), 10) - parseInt(y.getAttribute('data-age'), 10); }
        if (sort === 'age-desc') { return parseInt(y.getAttribute('data-age'), 10) - parseInt(x.getAttribute('data-age'), 10); }
        if (sort === 'popular') { return parseInt(y.getAttribute('data-likes'), 10) - parseInt(x.getAttribute('data-likes'), 10); }
        return parseInt(x.getAttribute('data-order'), 10) - parseInt(y.getAttribute('data-order'), 10);
      });
      sorted.forEach(function (card) { grid.appendChild(card); });
      if (countEl) {
        countEl.textContent = visible === cards.length
          ? 'Showing all ' + cards.length + ' people'
          : 'Showing ' + visible + ' of ' + cards.length + ' people';
      }
      if (emptyEl) { emptyEl.hidden = visible !== 0; }
    }
    ['f-age', 'f-km', 'f-intent', 'f-sort'].forEach(function (id) {
      $('#' + id).addEventListener('change', applyFilters);
    });
    filterBar.addEventListener('submit', function (event) { event.preventDefault(); applyFilters(); });
    applyFilters();
  }

  /* ---- Profile page: swap content by ?id= ---------------------------------------------- */
  if (PAGE === 'profile') {
    var params = new URLSearchParams(window.location.search);
    var id = params.get('id');
    var p = id && PROFILES[id] ? PROFILES[id] : PROFILES.p01;
    var pid = id && PROFILES[id] ? id : 'p01';

    if (pid === 'p01' && !id) { /* default markup already correct */ }
    if (PROFILES[id]) {
      var idx = ORDER.indexOf(pid);
      var similarIds = [];
      for (var i = 1; similarIds.length < 4; i++) {
        var candidate = ORDER[(idx + i) % ORDER.length];
        if (candidate !== pid) { similarIds.push(candidate); }
      }

      $('#profile-name').textContent = p.name + ', ' + p.age;
      document.title = p.name + ', ' + p.age + ' - Heartlane Profile';
      $('#profile-place').textContent = p.city + ', ' + p.km + ' km away';
      var statusEl = $('#profile-status');
      statusEl.innerHTML = p.online
        ? '<span class="dot-live" aria-hidden="true"></span> Online now'
        : '<span class="dot-live" aria-hidden="true"></span> Active today';
      $('#profile-about').textContent = p.about;
      $('#profile-looking').textContent = p.looking;
      var tags = $('#profile-tags');
      tags.innerHTML = '';
      p.tags.forEach(function (t) {
        var li = document.createElement('li');
        li.className = 'chip';
        li.textContent = t;
        tags.appendChild(li);
      });
      var aboutH = $('.profile-info h2');
      if (aboutH) { aboutH.textContent = 'About ' + p.name; }
      $$('.like-btn-big').forEach(function (btn) {
        btn.setAttribute('data-id', pid);
        btn.setAttribute('aria-label', 'Like ' + p.name);
      });
      $$('.like-btn-big .like-count').forEach(function (el) { el.textContent = String(p.likes); });

      /* gallery: main photo + 4 crops of the same person */
      var crops = ['assets/img/' + pid + '.webp', 'assets/img/' + pid + 'b.webp', 'assets/img/' + pid + 'c.webp', 'assets/img/' + pid + 'd.webp'];
      var mainImg = $('#gallery-main');
      mainImg.src = crops[0];
      var altText = 'Portrait of ' + p.name + ' from ' + p.city;
      $$('.thumb').forEach(function (thumb, t) {
        thumb.setAttribute('data-full', crops[t]);
        $('img', thumb).src = crops[t];
        $('img', thumb).alt = altText + ', crop ' + (t + 1);
      });
      mainImg.alt = altText;

      /* similar people cards */
      var similarGrid = $('#similar-grid');
      var intentLabel = INTENTS[p.intent];
      similarGrid.innerHTML = '';
      similarIds.forEach(function (sid) {
        var s = PROFILES[sid];
        var art = document.createElement('article');
        art.className = 'profile-card';
        var likedText = s.online ? 'Online now' : 'Active today';
        art.innerHTML =
          '<a class="card-link" href="profile.html?id=' + sid + '">' +
          '<img src="assets/img/' + sid + '.webp" alt="Portrait of ' + s.name + '" width="480" height="600" loading="lazy">' +
          '<span class="card-tag' + (s.online ? '' : ' card-tag-soft') + '">' + likedText + '</span>' +
          '<span class="card-meta"><strong>' + s.name + ', ' + s.age + '</strong><span>' + s.km + ' km away - ' + INTENTS[s.intent] + '</span></span>' +
          '</a>' +
          '<button class="like-btn" type="button" data-id="' + sid + '" aria-pressed="false" aria-label="Like ' + s.name + '"><svg aria-hidden="true"><use href="#i-heart-fill"></use></svg><span class="like-count">' + s.likes + '</span></button>';
        similarGrid.appendChild(art);
      });
      paintLikes();
    }

    /* gallery thumbs swap the main photo */
    $$('.thumb').forEach(function (thumb) {
      thumb.addEventListener('click', function () {
        $$('.thumb').forEach(function (t) { t.classList.remove('is-active'); });
        thumb.classList.add('is-active');
        var mainImg = $('#gallery-main');
        mainImg.src = thumb.getAttribute('data-full');
      });
    });
  }

  /* ---- Index: quick sign-up widget -------------------------------------------------------- */
  var quickForm = $('#quick-form');
  if (quickForm) {
    var qAge = $('#q-age');
    var qAgeOut = $('#q-age-out');
    if (qAge) {
      qAge.addEventListener('input', function () { if (qAgeOut) { qAgeOut.textContent = qAge.value; } });
    }
    quickForm.addEventListener('submit', function (event) {
      var email = $('#q-email');
      var err = $('#q-email-error');
      var value = (email.value || '').trim();
      var valid = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value);
      if (!valid) {
        event.preventDefault();
        if (err) { err.hidden = false; }
        email.setAttribute('aria-invalid', 'true');
        email.focus();
        return;
      }
      if (err) { err.hidden = true; }
      email.removeAttribute('aria-invalid');
      /* Build the continuation URL ourselves so the submit event stays local
         (the browser pixel treats every submit as a Lead). */
      event.preventDefault();
      var query = new URLSearchParams();
      query.set('me', $('#q-me').value);
      query.set('seek', $('#q-seek').value);
      query.set('age', qAge ? qAge.value : '27');
      query.set('email', value);
      window.location.assign('signup.html?' + query.toString());
    });
  }

  /* ---- Sign-up: four steps ------------------------------------------------------------------ */
  var form = $('#signup-form');
  if (form) {
    var stepWrap = $('.signup-progress');
    var stepLabel = $('#signup-step-label');
    var backBtn = $('#step-back');
    var nextBtn = $('#step-next');
    var finishBtn = $('#step-finish');
    var step = 1;
    var STEP_NAMES = ['About you', 'Your date of birth', 'Email and password', 'Photo and consent'];

    /* populate date of birth selects */
    var daySel = $('#dob-day');
    var yearSel = $('#dob-year');
    var now = new Date();
    var thisYear = now.getFullYear();
    if (daySel) {
      for (var d = 1; d <= 31; d++) {
        var opt = document.createElement('option');
        opt.value = String(d);
        opt.textContent = String(d);
        daySel.appendChild(opt);
      }
    }
    if (yearSel) {
      for (var y = thisYear - 18; y >= thisYear - 90; y--) {
        var optY = document.createElement('option');
        optY.value = String(y);
        optY.textContent = String(y);
        yearSel.appendChild(optY);
      }
    }

    /* prefill from the quick widget (?me=..&seek=..&age=..&email=..) */
    var inParams = new URLSearchParams(window.location.search);
    var preMe = inParams.get('me');
    var preSeek = inParams.get('seek');
    var preAge = parseInt(inParams.get('age'), 10);
    var preEmail = inParams.get('email');
    if (preMe) {
      var meInput = $('input[name="me"][value="' + preMe + '"]');
      if (meInput) { meInput.checked = true; }
    }
    if (preSeek) {
      var seekInput = $('input[name="seek"][value="' + preSeek + '"]');
      if (seekInput) { seekInput.checked = true; }
    }
    if (preEmail) { $('#su-email').value = preEmail; }
    if (preAge && preAge >= 18 && preAge <= 60 && yearSel) {
      var approxYear = thisYear - preAge;
      $$('option', yearSel).forEach(function (opt) { opt.selected = (opt.value === String(approxYear)); });
    }

    function setError(id, show) {
      var el = $('#' + id);
      if (el) { el.hidden = !show; }
      return !show;
    }
    function showStep(n) {
      $$('.step', form).forEach(function (f) { f.hidden = true; f.classList.remove('is-active'); });
      var target = $('#step-' + n);
      target.hidden = false;
      target.classList.add('is-active');
      if (stepWrap) {
        stepWrap.setAttribute('data-step', String(n));
        stepWrap.setAttribute('aria-valuenow', String(n * 25));
      }
      if (stepLabel) { stepLabel.textContent = 'Step ' + n + ' of 4 - ' + STEP_NAMES[n - 1]; }
      if (backBtn) { backBtn.hidden = n === 1; }
      if (nextBtn) { nextBtn.hidden = n === 4; }
      if (finishBtn) { finishBtn.hidden = n !== 4; }
    }
    function ageFromDob() {
      var day = parseInt($('#dob-day').value, 10);
      var month = parseInt($('#dob-month').value, 10);
      var year = parseInt($('#dob-year').value, 10);
      if (!day || !month || !year) { return null; }
      var birth = new Date(year, month - 1, day);
      var age = now.getFullYear() - birth.getFullYear();
      var m = now.getMonth() - birth.getMonth();
      if (m < 0 || (m === 0 && now.getDate() < birth.getDate())) { age--; }
      return age;
    }
    function validateStep(n) {
      if (n === 1) {
        var meOk = !!$('input[name="me"]:checked');
        var seekOk = !!$('input[name="seek"]:checked');
        setError('me-error', !meOk);
        setError('seek-error', !seekOk);
        return meOk && seekOk;
      }
      if (n === 2) {
        var complete = $('#dob-day').value && $('#dob-month').value && yearSel.value;
        if (!complete) {
          setError('dob-error', true);
          setError('dob-underage', false);
          return false;
        }
        setError('dob-error', false);
        var age = ageFromDob();
        if (age !== null && age < 18) {
          setError('dob-underage', true);
          return false;
        }
        setError('dob-underage', false);
        return true;
      }
      if (n === 3) {
        var email = $('#su-email').value.trim();
        var emailOk = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email);
        setError('su-email-error', !emailOk);
        var pass = $('#su-pass').value;
        var passOk = pass.length >= 8;
        setError('su-pass-error', !passOk);
        return emailOk && passOk;
      }
      return true;
    }
    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        if (!validateStep(step)) { return; }
        step = Math.min(4, step + 1);
        showStep(step);
      });
    }
    if (backBtn) {
      backBtn.addEventListener('click', function () {
        step = Math.max(1, step - 1);
        showStep(step);
      });
    }
    /* live strength meter */
    var passInput = $('#su-pass');
    var strength = $('#pass-strength');
    if (passInput && strength) {
      passInput.addEventListener('input', function () {
        var v = passInput.value;
        var score = 0;
        if (v.length >= 8) { score++; }
        if (v.length >= 12) { score++; }
        if (/[A-Z]/.test(v) && /[a-z]/.test(v)) { score++; }
        if (/\d/.test(v)) { score++; }
        if (/[^A-Za-z0-9]/.test(v)) { score++; }
        var level = v.length === 0 ? 'empty' : (score <= 2 ? 'weak' : (score === 3 ? 'fair' : 'strong'));
        strength.setAttribute('data-level', level);
        var text = $('.pass-text', strength);
        if (text) {
          text.textContent = v.length === 0 ? 'At least 8 characters. Longer is stronger.'
            : (level === 'weak' ? 'Weak - add more characters or a number.'
            : (level === 'fair' ? 'Fair - a mix of cases, numbers or symbols makes it strong.' : 'Strong - good to go.'));
        }
      });
    }
    /* show/hide password */
    var passToggle = $('#pass-toggle');
    if (passToggle && passInput) {
      passToggle.addEventListener('click', function () {
        var show = passInput.type === 'password';
        passInput.type = show ? 'text' : 'password';
        passToggle.setAttribute('aria-pressed', show ? 'true' : 'false');
        passToggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        passInput.focus();
      });
    }
    /* optional photo: styled picker with preview */
    var photoInput = $('#su-photo');
    var preview = $('#file-preview');
    var previewImg = $('#file-preview-img');
    var fileName = $('#file-name');
    if (photoInput) {
      photoInput.addEventListener('change', function () {
        var file = photoInput.files && photoInput.files[0];
        if (!file) { return; }
        var okType = ['image/jpeg', 'image/png', 'image/webp'].indexOf(file.type) !== -1;
        setError('su-photo-error', !okType);
        if (!okType) { photoInput.value = ''; if (preview) { preview.hidden = true; } return; }
        if (preview && previewImg && fileName) {
          previewImg.src = URL.createObjectURL(file);
          previewImg.alt = 'Preview of the photo you chose';
          fileName.textContent = file.name + ' - stays on this device until you publish it.';
          preview.hidden = false;
        }
      });
    }
    /* submit: validate all, hand the payload to the CRM hook, then thanks.html */
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      /* validate the first three steps; jump back to the first problem */
      for (var s = 1; s <= 3; s++) {
        if (!validateStep(s)) { step = s; showStep(step); return; }
      }
      var consent = $('#su-consent');
      var consentOk = consent && consent.checked;
      setError('su-consent-error', !consentOk);
      if (!consentOk) { step = 4; showStep(step); return; }
      var payload = {
        me: ($('input[name="me"]:checked') || {}).value || '',
        seek: ($('input[name="seek"]:checked') || {}).value || '',
        dob: $('#dob-year').value + '-' + $('#dob-month').value + '-' + $('#dob-day').value,
        email: $('#su-email').value.trim(),
        subid: SUBID,
        token: TOKEN
      };
      submitLead(payload, function () {
        window.location.assign('thanks.html');
      });
    });
    showStep(1);
  }

  /* ---- Footer year ------------------------------------------------------------------------ */
  var yearEl = $('#footer-year');
  if (yearEl) { yearEl.textContent = String(new Date().getFullYear()); }

  /* ---- The one integration point ------------------------------------------------------------
     Connect your CRM, affiliate network or order.php here. In this static
     template there is no backend: after the caller's callback fires, the
     flow continues on thanks.html (the tracker sends the Lead on open). */
  function submitLead(payload, done) {
    /* Example (do not enable in the template):
       fetch('https://your-crm.example/lead', { method: 'POST', body: JSON.stringify(payload) })
         .then(done).catch(done); */
    if (done) { done(); }
  }
})();
