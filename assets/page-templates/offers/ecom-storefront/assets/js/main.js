/* ============================================================
   Cartwell storefront behaviour
   Sections: helpers, product data, cart store, header, catalog,
   product page, tabs, cart page, checkout, thanks page,
   deep-link highlight, toasts
   ============================================================ */
(function () {
  'use strict';

  /* ---- 1. Helpers ------------------------------------------ */
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var money = function (n) { return '$' + n.toFixed(2); };
  var body = document.body;
  var page = body.getAttribute('data-page') || '';

  function initials(name) {
    var parts = String(name).trim().split(/\s+/);
    var out = (parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '');
    return out.toUpperCase() || 'C';
  }
  function dateLabel(iso) {
    var months = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
      'August', 'September', 'October', 'November', 'December'];
    var d = new Date(iso + 'T12:00:00');
    return months[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear();
  }

  /* ---- 2. Product data --------------------------------------
     Names, reviews and prices are fictional store data used by the
     cart and by product.html?id=... for every item. The catalog
     cards and the default product on product.html carry the same
     text in plain HTML, so the pages read as finished pages with
     scripting disabled. */
  var CAT_NAMES = {
    audio: 'Audio', workspace: 'Workspace', home: 'Home and Light',
    power: 'Power', bags: 'Bags and Travel', wear: 'Wearables'
  };

  var PRODUCTS = {
    p1: {
      name: 'Pulse ANC Wireless Headphones', cat: 'audio', price: 149.99, old: 199.99,
      rating: 4.8, count: 2412, blurb: '43-hour battery, hybrid noise cancelling, multipoint pairing.',
      variants: ['Midnight', 'Fog Grey', 'Slate Blue'],
      desc: 'The Pulse ANC pairs a 40 mm driver with a hybrid noise-cancelling system that measured 38 dB of attenuation on our bench. In daily use that is enough to quiet a commuter train and most office chatter without pressure on the ears.',
      desc2: 'Battery life is the headline number: 43 hours with cancelling off and 31 hours with it on, recharged over USB-C at 10 minutes for 4 hours of playback. Bluetooth 5.3 keeps a phone and a laptop connected at the same time, and calls pick up through two beam-forming microphones.',
      specs: [['Driver', '40 mm dynamic'], ['Noise cancelling', 'Hybrid, 38 dB measured'], ['Battery', '43 h off / 31 h ANC on'], ['Charging', 'USB-C, 10 min = 4 h'], ['Weight', '268 g'], ['Codecs', 'SBC, AAC, LDAC']],
      reviews: [
        { name: 'Marta Keller', date: '2026-12-11', stars: 5, text: 'Took them on four flights last month. The cabin rumble simply disappears and the pads stay comfortable over glasses.', photo: 'prod-p1-2' },
        { name: 'Jon Rees', date: '2026-12-02', stars: 5, text: 'Battery claim is honest. I charge them on Sundays and forget about them for the rest of the week.', photo: 'prod-p1-3' },
        { name: 'Ilona Petrova', date: '2026-11-24', stars: 4, text: 'Sound is warm and the app equalizer helps. The case is bulky though, it fills half my bag.', photo: '' },
        { name: 'Sam Ortiz', date: '2026-11-15', stars: 5, text: 'Multipoint actually works: calls from the laptop pause the music on the phone without re-pairing.', photo: 'prod-p1-2' },
        { name: 'Hannah Vogel', date: '2026-11-08', stars: 4, text: 'Great for the price. Touch controls need a firm tap, which I prefer over accidental triggers.', photo: '' },
        { name: 'Peter Lindqvist', date: '2026-10-30', stars: 5, text: 'Second pair I buy, the first one survived two years of daily commutes before the hinge cracked.', photo: 'prod-p1-3' }
      ]
    },
    p2: {
      name: 'Stage One Studio Headphones', cat: 'audio', price: 99.99, old: 129.99,
      rating: 4.6, count: 1148, blurb: 'Wired monitoring pair, 50 mm drivers, coiled cable.',
      variants: ['Black', 'Sand'],
      desc: 'A wired monitoring pair built around 50 mm drivers and a flat tuning that keeps vocals and guitars where the recording put them. The coiled cable stretches to 3 m without snagging a desk leg.',
      desc2: 'The pads and headband are replaceable, and the Y-piece on the cup unscrews with a coin, which is why repair shops keep recommending this model. Impedance sits at 32 ohms, so phones drive them loud enough for casual listening.',
      specs: [['Driver', '50 mm dynamic'], ['Impedance', '32 ohm'], ['Cable', 'Coiled, 1.2-3 m'], ['Weight', '294 g'], ['Pads', 'Replaceable, velour'], ['Fold', 'Flat only']],
      reviews: [
        { name: 'Tom Araya', date: '2026-12-09', stars: 5, text: 'Mix small demos on them at night and the translation to other speakers is surprisingly honest.', photo: 'prod-p2-2' },
        { name: 'Greta Molnar', date: '2026-11-28', stars: 4, text: 'Cable is thick and reeks of durability. Sound is neutral, bass heads should look elsewhere.', photo: '' },
        { name: 'Umar Farouk', date: '2026-11-19', stars: 5, text: 'Replaced the pads after a year for a few dollars. Try doing that with a sealed wireless pair.', photo: 'prod-p2-3' },
        { name: 'Lena Krause', date: '2026-11-05', stars: 4, text: 'Comfortable over long sessions once you bend the headband. Isolation is average.', photo: '' },
        { name: 'Diego Santos', date: '2026-10-26', stars: 5, text: 'Bought them for podcast editing, voices sound the same on every device afterwards.', photo: 'prod-p2-2' },
        { name: 'Aisha Bello', date: '2026-10-14', stars: 5, text: 'No batteries, no pairing, no surprises. Plugs in and works every single time.', photo: '' }
      ]
    },
    p3: {
      name: 'Dot Pro Wireless Earbuds', cat: 'audio', price: 69.99, old: 89.99,
      rating: 4.7, count: 3208, blurb: '6.5 h per charge, wireless charging case, IPX5.',
      variants: ['Charcoal', 'Ivory'],
      desc: 'Dot Pro earbuds run 6.5 hours per charge and the pocket case adds three more rounds, topped up on any Qi pad. The stems sit flush and the IPX5 rating shrugs off rain and gym sessions.',
      desc2: 'Controls are honest physical buttons, so pausing never triggers the wrong sensor. Calls hold up in wind thanks to a mesh-covered mic port, and the low-latency mode keeps video lips in sync.',
      specs: [['Battery', '6.5 h + 19.5 h case'], ['Charging', 'USB-C and Qi'], ['Rating', 'IPX5'], ['Codec', 'AAC, SBC'], ['Weight', '5.1 g per bud'], ['Latency mode', 'Yes, 80 ms']],
      reviews: [
        { name: 'Rita Alvarez', date: '2026-12-12', stars: 5, text: 'The case is tiny and the buttons do exactly what the manual says. Rain on a run changed nothing.', photo: 'prod-p3-2' },
        { name: 'Kofi Mensah', date: '2026-12-01', stars: 4, text: 'Sound leans bright. With the app EQ pulled down two steps they suit my taste perfectly.', photo: '' },
        { name: 'Sven Olsen', date: '2026-11-21', stars: 5, text: 'Six months of gym use, no rattle, no battery drama. Charging on the same pad as my phone.', photo: 'prod-p3-3' },
        { name: 'Pia Novak', date: '2026-11-10', stars: 5, text: 'Calls are clear enough that colleagues stopped asking me to repeat myself.', photo: '' },
        { name: 'Marcus Reid', date: '2026-10-29', stars: 4, text: 'Wish the case had a bit more grip, it slides off a desk easily. Otherwise flawless for the price.', photo: 'prod-p3-2' },
        { name: 'Yara Haddad', date: '2026-10-18', stars: 5, text: 'Bought a second pair for my brother after mine survived a washing machine cycle.', photo: '' }
      ]
    },
    p4: {
      name: 'Core S30 Bookshelf Speakers', cat: 'audio', price: 94.99, old: 119.99,
      rating: 4.5, count: 742, blurb: 'Paired two-way set, optical and Bluetooth inputs.',
      variants: ['Walnut', 'Black'],
      desc: 'A paired two-way set with a four-inch woofer and a silk dome tweeter per side. In a sixteen square metre room they run loud and clean, and the mids stay composed when the chorus hits.',
      desc2: 'The back panel carries optical, RCA and a sub output, so the same pair serves a TV tonight and a turntable on the weekend. Bluetooth 5.0 pairs from the front knob in a couple of seconds.',
      specs: [['Drivers', '4 in woofer + 1 in tweeter'], ['Power', '2 x 30 W, mains'], ['Inputs', 'Optical, RCA, BT 5.0'], ['Range', '60 Hz - 20 kHz'], ['Grilles', 'Magnetic'], ['Size', '175 x 290 x 240 mm']],
      reviews: [
        { name: 'Andrei Koslov', date: '2026-12-06', stars: 5, text: 'Fed them from the TV optical out and the dialogue finally sits above the explosions.', photo: 'prod-p4-2' },
        { name: 'Bea Fontaine', date: '2026-11-22', stars: 4, text: 'Beautiful cabinets for the money. They ask for a sub once you start watching films.', photo: '' },
        { name: 'Nils Berger', date: '2026-11-13', stars: 5, text: 'Vinyl through RCA sounds warm, Bluetooth from the laptop is instant. No complaints.', photo: 'prod-p4-3' },
        { name: 'Cara Whitfield', date: '2026-10-31', stars: 4, text: 'Set them 30 cm from the wall as the manual says and the bass tightened right up.', photo: '' },
        { name: 'Ion Petrescu', date: '2026-10-20', stars: 5, text: 'Replaced a soundbar with these. Music nights won, obviously.', photo: 'prod-p4-2' },
        { name: 'Maja Lind', date: '2026-10-09', stars: 4, text: 'Remote is tiny and basic, but the knob on the front is what I use anyway.', photo: '' }
      ]
    },
    p5: {
      name: 'K2 TKL Mechanical Keyboard', cat: 'workspace', price: 94.99, old: 119.99,
      rating: 4.8, count: 1976, blurb: 'Hot-swap, gasket mount, three connection modes.',
      variants: ['Brown tactile', 'Red linear', 'Pink silent'],
      desc: 'A tenkeyless board with hot-swap sockets, so the sound changes in a minute without a soldering iron. The gasket-mounted plate and two layers of foam take the ping out of the case.',
      desc2: 'One USB-C cable, a 2.4 GHz dongle or Bluetooth for three devices: the switch sits on the back and remembers each pairing. The 4000 mAh pack ran our backlit board for 90 hours of mixed typing.',
      specs: [['Layout', 'TKL, 87 keys'], ['Switches', 'Hot-swap, 3 or 5 pin'], ['Connection', 'USB-C, 2.4 GHz, BT'], ['Battery', '4000 mAh, 90 h'], ['Keycaps', 'PBT double-shot'], ['Weight', '812 g']],
      reviews: [
        { name: 'Leo Marsh', date: '2026-12-13', stars: 5, text: 'Swapped in silent switches in ten minutes. My flatmates noticed the difference before I did.', photo: 'prod-p5-2' },
        { name: 'Anke DeVries', date: '2026-12-03', stars: 5, text: 'Three devices paired: work laptop on the dongle, home PC on cable, tablet on Bluetooth.', photo: '' },
        { name: 'Ravi Chandra', date: '2026-11-23', stars: 4, text: 'Stabilizers rattle on the spacebar out of the box; a drop of lube fixed it completely.', photo: 'prod-p5-3' },
        { name: 'Elin Sjoberg', date: '2026-11-12', stars: 5, text: 'The gasket mount makes a real difference, it sounds like a much pricier board.', photo: '' },
        { name: 'Bruno Costa', date: '2026-10-28', stars: 5, text: 'Ninety hours of battery is not marketing fluff, I charge it about twice a month.', photo: 'prod-p5-2' },
        { name: 'Faye Dunlop', date: '2026-10-15', stars: 4, text: 'PBT caps are thick and honest. The font on the F-row is a bit nerdy but I got used to it.', photo: '' }
      ]
    },
    p6: {
      name: 'Slim Wireless Keyboard', cat: 'workspace', price: 45.99, old: 59.99,
      rating: 4.4, count: 987, blurb: 'Scissor keys, 2.4 GHz plus Bluetooth, quiet profile.',
      variants: ['Graphite', 'White'],
      desc: 'A low-profile board with scissor switches that stay quiet through long typing days. At 14 mm thick it slides into a laptop sleeve, and the built-in cradle holds a phone upright.',
      desc2: 'The single AA cell runs the board for about a year of office use, so there is nothing to charge. Media keys and a full number row make it a sensible desk partner for spreadsheets.',
      specs: [['Layout', 'Full size, 104 keys'], ['Switches', 'Scissor, 1.8 mm travel'], ['Connection', '2.4 GHz, BT x2'], ['Power', '1 x AA, about 12 months'], ['Weight', '530 g'], ['Extras', 'Phone cradle']],
      reviews: [
        { name: 'Nora Blake', date: '2026-12-07', stars: 4, text: 'Quiet enough for a shared office and the cradle actually gets used every day.', photo: 'prod-p6-2' },
        { name: 'George Papadopoulos', date: '2026-11-25', stars: 5, text: 'One AA battery since March and the indicator still shows full. Sold.', photo: '' },
        { name: 'Sara Iqbal', date: '2026-11-16', stars: 4, text: 'Keys feel light and quick. It is not a mechanical board, and it does not pretend to be.', photo: 'prod-p6-3' },
        { name: 'Tim Voss', date: '2026-11-02', stars: 4, text: 'Switches between my desktop and work laptop with one button press, no lag.', photo: '' },
        { name: 'Elena Marin', date: '2026-10-21', stars: 5, text: 'Slips into my bag for hot-desking days. The white one wipes clean of coffee dust.', photo: 'prod-p6-2' },
        { name: 'Jakub Nowak', date: '2026-10-10', stars: 4, text: 'Solid budget pick. The plastic feet could grip a glass desk a bit better.', photo: '' }
      ]
    },
    p7: {
      name: 'Glide Ergonomic Mouse', cat: 'workspace', price: 29.99, old: 39.99,
      rating: 4.6, count: 2530, blurb: 'Vertical grip, silent clicks, 4000 DPI.',
      variants: ['Graphite', 'Slate'],
      desc: 'The Glide holds the hand at a 54 degree angle, which took the ache out of long spreadsheet days for our whole test team. Silent switches keep the clicks from travelling through a thin wall.',
      desc2: 'A single AA battery lasts roughly ten months, and the DPI button steps between 800, 1600 and 4000 for design work. The dongle stores inside the battery hatch, handy in a laptop bag.',
      specs: [['Grip angle', '54 degrees'], ['Sensor', 'Optical, up to 4000 DPI'], ['Clicks', 'Silent, 5 M rated'], ['Power', '1 x AA, about 10 months'], ['Connection', '2.4 GHz dongle'], ['Weight', '118 g']],
      reviews: [
        { name: 'Omar Fayed', date: '2026-12-10', stars: 5, text: 'Wrist pain gone after the first week. Two colleagues ordered one after trying mine.', photo: 'prod-p7-2' },
        { name: 'Vera Lindgren', date: '2026-11-30', stars: 4, text: 'Silent clicks are the quietest I have used. Took two days to unlearn a normal grip.', photo: '' },
        { name: 'Paul Ngata', date: '2026-11-18', stars: 5, text: 'Battery is still on the original cell after eight months of daily use.', photo: 'prod-p7-3' },
        { name: 'Ines Carvalho', date: '2026-11-06', stars: 4, text: 'The 4000 DPI setting is quick in Illustrator, and 800 is calm for documents.', photo: '' },
        { name: 'Henrik Dahl', date: '2026-10-24', stars: 5, text: 'Left hand stays relaxed on 3D reviews. Thumb rest is in the right place.', photo: '' },
        { name: 'Lucy Tan', date: '2026-10-12', stars: 4, text: 'Scroll wheel is a bit stiff at first. A week later I stopped noticing.', photo: 'prod-p7-2' }
      ]
    },
    p8: {
      name: 'Rise Laptop Stand', cat: 'workspace', price: 39.99, old: 49.99,
      rating: 4.7, count: 1305, blurb: 'Aluminum, six heights, folds flat for travel.',
      variants: ['Black', 'Silver'],
      desc: 'A hinged aluminum stand that lifts a 16-inch laptop to eye level in six locked heights. The open frame lets the fans breathe, and silicone pads hold the machine without scratching the lid.',
      desc2: 'It folds to 24 cm and 280 g, thin enough for the laptop sleeve itself. The front lip keeps the screen open for one-finger grabbing, which reviewers keep mentioning after weeks of use.',
      specs: [['Material', 'Aluminum, silicone pads'], ['Heights', '6, 12 to 21 cm'], ['Load', 'Up to 8 kg'], ['Fits', '11 - 17 in laptops'], ['Folded size', '24 x 7 cm'], ['Weight', '280 g']],
      reviews: [
        { name: 'Maya Sørensen', date: '2026-12-08', stars: 5, text: 'Neck pain settled once the screen came up to eye level. Solid at the highest setting.', photo: 'prod-p8-2' },
        { name: 'Tobias Kruger', date: '2026-11-26', stars: 5, text: 'Lives in my backpack, the laptop fans finally get some air on the road.', photo: '' },
        { name: 'Amelia Rossi', date: '2026-11-15', stars: 4, text: 'Wobbles a millimetre when typing hard on the laptop deck. With an external keyboard it is perfect.', photo: 'prod-p8-3' },
        { name: 'Dan Petrov', date: '2026-11-04', stars: 5, text: 'The hinge holds its height for months, no sagging with a heavy 16-inch machine.', photo: '' },
        { name: 'Zoe Charles', date: '2026-10-22', stars: 4, text: 'Silicone pads grip well. The front lip makes opening the lid one-handed easy.', photo: 'prod-p8-2' },
        { name: 'Ali Rezaei', date: '2026-10-11', stars: 5, text: 'Second one for the office. At this price it beats every plastic riser we tried.', photo: '' }
      ]
    },
    p9: {
      name: 'Halo Desk Lamp', cat: 'home', price: 42.99, old: 54.99,
      rating: 4.6, count: 1688, blurb: 'Five brightness steps, warm 3000 K mode, USB out.',
      variants: ['Matte Black', 'Cream White'],
      desc: 'The Halo spreads soft light from a seven-watt panel behind a diffuser, so the page brightens without a glare line on the screen. Five brightness steps and a warm 3000 K evening mode cover the whole day.',
      desc2: 'A marble base keeps the arm planted, and it stays where you bend it without drifting. A USB-A port on the base tops up a phone, and the touch controls remember your last setting.',
      specs: [['Light', '7 W LED, 480 lm'], ['Modes', '5 brightness, 3000 K / 4000 K / 6000 K'], ['Base', 'Marble, 1.1 kg'], ['Extras', 'USB-A 5 W out'], ['Arm reach', '42 cm'], ['Weight', '940 g']],
      reviews: [
        { name: 'Ingrid Bakker', date: '2026-12-04', stars: 5, text: 'Reading light for late trains of thought, and the warm mode has taken over our evenings.', photo: 'prod-p9-2' },
        { name: 'Sofia Marias', date: '2026-11-27', stars: 4, text: 'Touch controls take a day to learn. After that, perfect lamp for a study desk.', photo: '' },
        { name: 'Adam Kowalski', date: '2026-11-17', stars: 5, text: 'The marble base is heavier than it looks, nothing tips this lamp over.', photo: 'prod-p9-3' },
        { name: 'Grace Okafor', date: '2026-11-05', stars: 5, text: 'Charges my phone from the base overnight, one less brick on the nightstand.', photo: '' },
        { name: 'Louis Moreau', date: '2026-10-23', stars: 4, text: 'Would love a memory for the exact brightness step, it remembers only the mode.', photo: 'prod-p9-2' },
        { name: 'Dana Stern', date: '2026-10-13', stars: 5, text: 'Bought a second one for the workshop. No glare on glossy tools or screens.', photo: '' }
      ]
    },
    p10: {
      name: 'Arc Floor Lamp', cat: 'home', price: 72.99, old: 89.99,
      rating: 4.5, count: 433, blurb: 'Reading corner light, brass stem, foot dimmer.',
      variants: ['Black', 'Brass'],
      desc: 'A slim floor lamp that turns a reading chair into a proper corner: the linen shade throws warm light downward while the brass stem stays out of the way. The foot switch runs a three-step dimmer.',
      desc2: 'Assembly is two screws and the whole lamp weighs four kilos, stable on rugs. It takes a standard E27 bulb, so you choose the tone; a 2700 K eight-watt LED ships in the box.',
      specs: [['Height', '152 cm'], ['Shade', 'Linen, 38 cm'], ['Bulb', 'E27, 8 W LED included'], ['Dimmer', '3 steps, foot switch'], ['Cable', '1.8 m, fabric'], ['Weight', '4.0 kg']],
      reviews: [
        { name: 'Hugo Vermeer', date: '2026-11-29', stars: 5, text: 'Exactly the cosy corner light the photos promise. The foot dimmer gets daily use.', photo: 'prod-p10-2' },
        { name: 'Frida Anders', date: '2026-11-14', stars: 4, text: 'Assembly took ten minutes alone. Would like a slightly longer cord for old rooms.', photo: '' },
        { name: 'Ibrahim Celik', date: '2026-11-01', stars: 5, text: 'Solid base, no tipping with the cat charging past it twice a night.', photo: 'prod-p10-3' },
        { name: 'Ann Foley', date: '2026-10-19', stars: 5, text: 'Swapped the included bulb for a dimmable 2200 K and the room finally feels finished.', photo: '' },
        { name: 'Pedro Lima', date: '2026-10-08', stars: 4, text: 'Shade is a touch smaller than the pictures suggest. Light pattern still covers the chair.', photo: 'prod-p10-2' },
        { name: 'Katya Sorokina', date: '2026-09-28', stars: 5, text: 'Third lamp we tried and the only one that did not buzz on the dimmer steps.', photo: '' }
      ]
    },
    p11: {
      name: 'Brew Gooseneck Kettle', cat: 'home', price: 34.99, old: 42.99,
      rating: 4.8, count: 2067, blurb: 'Precision pour spout, 1000 W, food steel.',
      variants: ['Matte Black', 'Steel'],
      desc: 'A pour-over kettle with a gooseneck spout that puts the water exactly where you look, at a pace the coffee bed can follow. The 1000-watt element brings 0.8 litres to a near boil in about four minutes.',
      desc2: 'The handle stays cool through back-to-back brews and the lid seats tight enough for a slow spiral pour. Inside and spout are food-grade steel with no plastic in the water path.',
      specs: [['Capacity', '0.8 L'], ['Power', '1000 W'], ['Body', 'Food-grade steel'], ['Spout', 'Gooseneck, precision'], ['Boil time', 'About 4 min'], ['Weight', '620 g']],
      reviews: [
        { name: 'Mikko Aalto', date: '2026-12-05', stars: 5, text: 'My pours finally look like the videos. Extraction evened out within the first bag of beans.', photo: 'prod-p11-2' },
        { name: 'Clara Diaz', date: '2026-11-24', stars: 5, text: 'Heats fast, pours slow, exactly what a kettle like this is for. No plastic taste at all.', photo: '' },
        { name: 'Owen Gallagher', date: '2026-11-12', stars: 4, text: 'Wish it had a temperature hold, but at this price the pure steel build wins.', photo: 'prod-p11-3' },
        { name: 'Nadia Rahman', date: '2026-10-30', stars: 5, text: 'Handle stays cool even on the third pour of the morning. Balanced spout, no drips.', photo: '' },
        { name: 'Stefan Weiss', date: '2026-10-17', stars: 5, text: 'Bought one for the office kitchen, arguments about bad coffee have ended.', photo: 'prod-p11-2' },
        { name: 'Ioana Dima', date: '2026-10-05', stars: 4, text: 'Small enough to travel to the cottage. Boil time is honest at four minutes.', photo: '' }
      ]
    },
    p12: {
      name: 'Volt 20K Power Bank', cat: 'power', price: 39.99, old: 49.99,
      rating: 4.6, count: 3421, blurb: '20,000 mAh, 30 W USB-C PD, charges a tablet.',
      variants: ['Teal', 'Graphite'],
      desc: 'A 20,000 mAh bank that refilled our test phone 4.1 times before flattening, with 30 watts over USB-C PD to push a tablet to half charge in 40 minutes. A four-dot gauge shows exactly what is left.',
      desc2: 'Both ports work at once, and low-current mode keeps earbuds and watches topped up overnight without shutting off. The rubberised shell survives being dropped on terminal floors, as ours was, twice.',
      specs: [['Capacity', '20,000 mAh / 74 Wh'], ['Output', 'USB-C 30 W PD, USB-A 18 W'], ['Recharge', '3.5 h with 30 W input'], ['Ports', 'USB-C in/out + USB-A'], ['Weight', '425 g'], ['Extras', 'Low-current mode']],
      reviews: [
        { name: 'Tomas Vrba', date: '2026-12-14', stars: 5, text: 'Flew three sectors with it and the laptop got a top-up at the gate each time.', photo: 'prod-p12-2' },
        { name: 'Leila Haddad', date: '2026-12-01', stars: 4, text: 'It is honest 20,000 mAh, four full phone charges. Weight is the price you pay.', photo: '' },
        { name: 'Jonas Weber', date: '2026-11-20', stars: 5, text: 'Charges itself in under four hours with my laptop charger. The gauge is actually accurate.', photo: 'prod-p12-3' },
        { name: 'Emma Sallis', date: '2026-11-08', stars: 5, text: 'Low-current mode keeps my watch charged overnight without cutting off.', photo: '' },
        { name: 'Andres Gil', date: '2026-10-25', stars: 4, text: 'Survived a drop onto airport tile with only a scuff. Charging a tablet is quick.', photo: 'prod-p12-2' },
        { name: 'Mira Kovacs', date: '2026-10-13', stars: 5, text: 'Bought two, one lives in the car emergency bag now. Never above room temp.', photo: '' }
      ]
    },
    p13: {
      name: 'Brick 30W USB-C Charger', cat: 'power', price: 22.99, old: 29.99,
      rating: 4.5, count: 1046, blurb: 'GaN brick, folds flat, two devices at once.',
      variants: ['White', 'Black'],
      desc: 'A palm-sized GaN charger that runs a phone at full speed and a laptop at 30 watts, with both ports live at once. The plug folds flat so it does not scratch everything else in the bag.',
      desc2: 'It stays cool enough to hold while charging, and the built-in chip negotiates safely with older USB-A devices through the second port. Two-pin EU and UK adapters ship in the box.',
      specs: [['Output', 'USB-C 30 W PD, USB-A 12 W'], ['Both ports', 'Split 18 W + 12 W'], ['Technology', 'GaN'], ['Plug', 'Folding, EU/UK adapters'], ['Size', '41 x 41 x 28 mm'], ['Weight', '62 g']],
      reviews: [
        { name: 'Filip Novotny', date: '2026-12-03', stars: 5, text: 'Replaced three wall warts in my bag. Runs cool even with phone and earbuds together.', photo: 'prod-p13-2' },
        { name: 'Gaby Laurent', date: '2026-11-21', stars: 4, text: 'Small, folds away, does what it says. The UK adapter clicks in solidly.', photo: '' },
        { name: 'Sam Whitaker', date: '2026-11-09', stars: 5, text: 'Half the size of my old laptop brick and the laptop does not complain.', photo: 'prod-p13-3' },
        { name: 'Nina Berg', date: '2026-10-27', stars: 5, text: 'Charges my phone and my readers earbuds overnight on the same plug.', photo: '' },
        { name: 'Karim Aziz', date: '2026-10-15', stars: 4, text: 'The 30 W line tops a phone in under an hour. Would like a second USB-C port.', photo: 'prod-p13-2' },
        { name: 'Beata Fialova', date: '2026-10-02', stars: 5, text: 'Travels in the pocket of every jacket now. Forgotten charger syndrome cured.', photo: '' }
      ]
    },
    p14: {
      name: 'Pad 15W Wireless Charger', cat: 'power', price: 19.99, old: 25.99,
      rating: 4.4, count: 874, blurb: 'Qi pad with anti-slip ring, works through cases.',
      variants: ['White', 'Black'],
      desc: 'A Qi charging pad with a rubber ring that keeps the phone centred while you drop it one-handed. It pushes the full 15 watts to supporting phones and works through cases up to 5 mm.',
      desc2: 'A small LED dims itself after ten seconds so the nightstand stays dark, and the pad skips charge when it detects keys or coins instead of cooking them. The 1.2 m cable is replaceable over USB-C.',
      specs: [['Standard', 'Qi, 5 / 7.5 / 10 / 15 W'], ['Case limit', 'Up to 5 mm'], ['Indicator', 'LED, auto-dim 10 s'], ['Safety', 'Foreign object detect'], ['Cable', '1.2 m USB-C'], ['Weight', '96 g']],
      reviews: [
        { name: 'Paula Serrano', date: '2026-11-30', stars: 4, text: 'Drops on centre every time thanks to the ring. Case stays on, no drama.', photo: 'prod-p14-2' },
        { name: 'Victor Almeida', date: '2026-11-18', stars: 5, text: 'The LED actually goes dark, unlike the glowing puck it replaced.', photo: '' },
        { name: 'Hana Suzuki', date: '2026-11-06', stars: 4, text: 'Charges at full speed with the slim case on. Thick wallet cases need removing.', photo: 'prod-p14-3' },
        { name: 'Marc Dubois', date: '2026-10-24', stars: 5, text: 'Keys on the pad while I empty my pockets: it refuses to cook them. Nice.', photo: '' },
        { name: 'Tessa Brunt', date: '2026-10-11', stars: 4, text: 'Does one job properly. Gets warm like every pad, never worryingly so.', photo: '' },
        { name: 'Andrei Marin', date: '2026-09-29', stars: 5, text: 'Second one for the office desk. Colleagues stopped borrowing my cable.', photo: 'prod-p14-2' }
      ]
    },
    p15: {
      name: 'Transit 24L Backpack', cat: 'bags', price: 64.99, old: 79.99,
      rating: 4.7, count: 1562, blurb: '16-inch laptop bay, luggage pass-through, rain flap.',
      variants: ['Black', 'Olive'],
      desc: 'A commuter pack with a clamshell laptop bay that opens flat at security, a luggage pass-through for airport days and a stowed rain flap in the bottom pocket. The 24 litres swallow a change of clothes and lunch without looking bulky.',
      desc2: 'Straps are padded where a loaded bag actually digs in, and the back panel breathes on warm platforms. YKK zips run the main openings, and every pocket closes, which ends the things-fall-out era.',
      specs: [['Volume', '24 L'], ['Laptop', 'Up to 16 in, clamshell'], ['Fabric', '900D recycled poly'], ['Zips', 'YKK'], ['Extras', 'Luggage pass-through, rain flap'], ['Weight', '1.1 kg']],
      reviews: [
        { name: 'Julia Weiss', date: '2026-12-09', stars: 5, text: 'Two months of daily commuting, including a downpour week. Laptop bone dry.', photo: 'prod-p15-2' },
        { name: 'Marek Zeman', date: '2026-11-26', stars: 5, text: 'The flat-opening laptop bay is worth it for airport days alone.', photo: '' },
        { name: 'Sara Lindqvist', date: '2026-11-13', stars: 4, text: 'Olive colour looks great. Would love one more small pocket for cables.', photo: 'prod-p15-3' },
        { name: 'Ben Okoye', date: '2026-10-30', stars: 5, text: 'Straps do not dig in with a 9 kg load. The pass-through slides over my case handle.', photo: 'prod-p15-2' },
        { name: 'Ava Thompson', date: '2026-10-16', stars: 5, text: 'Everything zips. After three bags that dropped my keys, this feels luxurious.', photo: '' },
        { name: 'Luca Ferrari', date: '2026-10-03', stars: 4, text: 'Holds shape well when half empty. Bottle pocket fits a 750 ml flask snugly.', photo: 'prod-p15-3' }
      ]
    },
    p16: {
      name: 'Side Kick Sling Bag', cat: 'bags', price: 28.99, old: 35.99,
      rating: 4.3, count: 519, blurb: '4 L crossbody for a tablet, cables and a paperback.',
      variants: ['Black', 'Tan'],
      desc: 'A four-litre sling that swallows a tablet, charging cables and a paperback, then swings to the front in one pull for security lines and shop counters. The strap pad is honest and the buckle is metal.',
      desc2: 'The main zip runs almost to the bottom of the side, so the bag opens like a book rather than a slot. A hidden pocket at the back takes a passport or a phone with nothing printing through.',
      specs: [['Volume', '4 L'], ['Tablet', 'Up to 11 in'], ['Strap', 'Adjustable, padded'], ['Buckle', 'Aluminium'], ['Hidden pocket', 'Yes, back panel'], ['Weight', '260 g']],
      reviews: [
        { name: 'Danny Cooper', date: '2026-11-28', stars: 4, text: 'City days only, and that is exactly what I wanted. Swings forward in one motion.', photo: 'prod-p16-2' },
        { name: 'Marie Lefevre', date: '2026-11-15', stars: 4, text: 'Fits my e-reader, cables, keys and sunglasses. The tan colour wipes clean.', photo: '' },
        { name: 'Tomas Ruiz', date: '2026-11-02', stars: 4, text: 'Metal buckle feels trustworthy. Wish the strap pad slid more easily.', photo: 'prod-p16-3' },
        { name: 'Katrina Wolff', date: '2026-10-20', stars: 5, text: 'Passport in the hidden pocket, hands free, no bag on my back in summer.', photo: '' },
        { name: 'Nate Ellis', date: '2026-10-06', stars: 4, text: 'Opens wider than it looks. The zipper pull is quiet, which I did not expect to care about.', photo: 'prod-p16-2' },
        { name: 'Sofia Ren', date: '2026-09-24', stars: 4, text: 'Three months in, zips still smooth. Small enough to forget I am wearing it.', photo: '' }
      ]
    },
    p17: {
      name: 'Trace GPS Sports Watch', cat: 'wear', price: 79.99, old: 99.99,
      rating: 4.5, count: 928, blurb: 'GPS, 12-day battery, heart rate and sleep tracking.',
      variants: ['Black band', 'White band'],
      desc: 'The Trace records runs and rides with GPS and a barometric altimeter, then turns the week into a readable plan: heart rate zones, sleep stages and a recovery score each morning. The transflective screen stays readable in direct sun.',
      desc2: 'Twelve days of smartwatch use or 26 hours with GPS running means weekend trips without a charger. Buttons, not a touchscreen, so cold or wet fingers still work, and straps pop off with one pin.',
      specs: [['Battery', '12 days smart / 26 h GPS'], ['Display', '1.2 in transflective MIP'], ['Sensors', 'GPS, HR, barometer, SpO2'], ['Water rating', '5 ATM'], ['Strap', 'Quick-release 20 mm'], ['Weight', '42 g']],
      reviews: [
        { name: 'Erik Nyberg', date: '2026-12-11', stars: 5, text: 'Two trail marathons on one charge. GPS locks on in seconds even under tree cover.', photo: 'prod-p17-2' },
        { name: 'Chloe Baptiste', date: '2026-11-29', stars: 4, text: 'Sleep tracking matches how the mornings feel. The recovery score is scarily honest.', photo: '' },
        { name: 'Josh Weller', date: '2026-11-16', stars: 5, text: 'Buttons work with gloves on. That alone puts it above the touchscreen watches I tried.', photo: 'prod-p17-3' },
        { name: 'Priya Nair', date: '2026-11-03', stars: 4, text: 'Wish the app charts exported to CSV. Everything else on the watch is solid.', photo: '' },
        { name: 'Milo Doran', date: '2026-10-21', stars: 5, text: 'Swims twice a week, pool and open water. Zero fogging, zero complaints.', photo: 'prod-p17-2' },
        { name: 'Ana Beltran', date: '2026-10-07', stars: 5, text: 'Swapped to the white band for evenings. Looks like a normal watch at dinner.', photo: '' }
      ]
    },
    p18: {
      name: 'Loft Laptop Riser', cat: 'workspace', price: 47.99, old: 59.99,
      rating: 4.5, count: 612, blurb: 'Fixed 18 cm riser, oak legs, steel frame.',
      variants: ['Black', 'Oak'],
      desc: 'A fixed-height riser that puts a laptop screen 18 cm higher in one motion, no fiddling with hinges every morning. Oak legs on a steel frame hold a 17-inch machine with a stable, furniture-grade stance.',
      desc2: 'The deck is 26 cm deep, leaving room for a small dock underneath, and the open back passes cables cleanly. At 950 g it is a desk fixture, not a travel piece, and it looks like one on purpose.',
      specs: [['Height', '18 cm fixed'], ['Deck', 'Steel, 26 x 24 cm'], ['Legs', 'Oak'], ['Load', 'Up to 10 kg'], ['Cable pass', 'Rear slot'], ['Weight', '950 g']],
      reviews: [
        { name: 'Anna Kovac', date: '2026-12-02', stars: 5, text: 'The oak legs look like furniture, not office plastic. Screen sits exactly right.', photo: 'prod-p18-2' },
        { name: 'Rob Harrington', date: '2026-11-19', stars: 4, text: 'Fixed height is the point. No wobble at all when typing on the laptop.', photo: '' },
        { name: 'Elif Kaya', date: '2026-11-07', stars: 5, text: 'My mini dock hides under the deck and the cable slot keeps the desk clean.', photo: 'prod-p18-3' },
        { name: 'Martin Duval', date: '2026-10-26', stars: 4, text: 'Solid and handsome. If you switch between sitting and standing all day, get the hinged kind.', photo: '' },
        { name: 'Iris Vandenberg', date: '2026-10-13', stars: 5, text: 'Bought two for the studio. Clients comment on the desk now, honestly.', photo: 'prod-p18-2' },
        { name: 'Pawel Zielinski', date: '2026-09-30', stars: 5, text: 'Zero assembly beyond screwing the legs in. Feels like it will outlive the laptop.', photo: '' }
      ]
    }
  };

  var ORDER = ['p1', 'p3', 'p5', 'p7', 'p9', 'p12', 'p15', 'p17', 'p2', 'p6', 'p11', 'p14', 'p4', 'p8', 'p10', 'p13', 'p16', 'p18'];
  var PAGE_SIZE = 12;

  /* ---- 3. Cart store ----------------------------------------- */
  var CART_KEY = 'cartwell_cart';
  var ORDER_KEY = 'cartwell_last_order';
  var PROMO = { WELCOME10: 0.10 };
  var FREE_SHIP = 49, SHIP_COST = 4.95, EXPRESS = 12.90;

  function readCart() {
    try {
      var raw = JSON.parse(localStorage.getItem(CART_KEY) || '{}');
      var out = {};
      Object.keys(raw).forEach(function (id) {
        if (PRODUCTS[id] && raw[id] > 0) { out[id] = Math.min(9, Math.floor(raw[id])); }
      });
      return out;
    } catch (e) { return {}; }
  }
  function writeCart(cart) {
    localStorage.setItem(CART_KEY, JSON.stringify(cart));
    updateCartCount();
  }
  function cartCount(cart) {
    cart = cart || readCart();
    var n = 0;
    Object.keys(cart).forEach(function (id) { n += cart[id]; });
    return n;
  }
  function updateCartCount() {
    $$('[data-cart-count]').forEach(function (el) {
      el.textContent = String(cartCount());
    });
  }
  function addToCart(id, qty, silent) {
    if (!PRODUCTS[id]) { return; }
    var cart = readCart();
    cart[id] = Math.min(9, (cart[id] || 0) + (qty || 1));
    writeCart(cart);
    if (!silent) { toast(PRODUCTS[id].name + ' added to the cart'); }
  }

  /* ---- 4. Toasts ---------------------------------------------- */
  var toastTimer = null;
  function toast(text) {
    var el = $('#toast');
    if (!el) { return; }
    el.textContent = text;
    el.classList.add('is-visible');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.classList.remove('is-visible'); }, 2600);
  }

  /* ---- 5. Header ---------------------------------------------- */
  function initHeader() {
    var burger = $('#burger'), nav = $('#site-nav');
    function close() {
      if (nav && nav.classList.contains('is-open')) {
        nav.classList.remove('is-open');
        if (burger) { burger.setAttribute('aria-expanded', 'false'); }
      }
    }
    if (burger && nav) {
      burger.addEventListener('click', function () {
        var open = nav.classList.toggle('is-open');
        burger.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
      document.addEventListener('click', function (e) {
        if (!nav.contains(e.target) && !burger.contains(e.target)) { close(); }
      });
    }
    $$('a[data-scroll]').forEach(function (link) {
      link.addEventListener('click', function (event) {
        var id = link.getAttribute('data-goto') || link.getAttribute('href').slice(1);
        var target = document.getElementById(id);
        if (!target) { return; }
        event.preventDefault();
        close();
        window.scrollTo({ top: target.getBoundingClientRect().top + window.pageYOffset - 74, behavior: 'smooth' });
      });
    });
    updateCartCount();
  }

  /* ---- 6. Catalog: filters, sorting, load more ----------------- */
  function initCatalog() {
    var grid = $('#catalog-grid');
    if (!grid) { return; }
    var cards = $$('.card', grid);
    var catSel = $('#filter-cat');
    var priceRange = $('#filter-price');
    var priceOut = $('#filter-price-out');
    var ratingSel = $('#filter-rating');
    var sortSel = $('#sort');
    var searchInput = $('#catalog-search');
    var moreBtn = $('#load-more');
    var emptyBox = $('#catalog-empty');
    var resetBtn = $('#filter-reset');
    var resultOut = $('#catalog-result');
    var visible = PAGE_SIZE;

    function cardPasses(card) {
      if (catSel && catSel.value !== 'all' && card.getAttribute('data-cat') !== catSel.value) { return false; }
      var max = priceRange ? Number(priceRange.value) : 200;
      if (Number(card.getAttribute('data-price')) > max) { return false; }
      var min = ratingSel ? Number(ratingSel.value || 0) : 0;
      if (Number(card.getAttribute('data-rating')) < min) { return false; }
      if (searchInput && searchInput.value.trim()) {
        var q = searchInput.value.trim().toLowerCase();
        var name = (card.getAttribute('data-name') || '') + ' ' + (card.textContent || '').toLowerCase();
        if (name.indexOf(q) === -1) { return false; }
      }
      return true;
    }

    function apply() {
      var list = cards.filter(cardPasses);
      if (sortSel) {
        var mode = sortSel.value;
        list.sort(function (a, b) {
          var pa = Number(a.getAttribute('data-price')), pb = Number(b.getAttribute('data-price'));
          var ra = Number(a.getAttribute('data-rating')), rb = Number(b.getAttribute('data-rating'));
          var da = Number(a.getAttribute('data-old')) - pa, db = Number(b.getAttribute('data-old')) - pb;
          if (mode === 'price-asc') { return pa - pb; }
          if (mode === 'price-desc') { return pb - pa; }
          if (mode === 'rating') { return rb - ra; }
          if (mode === 'discount') { return db - da; }
          return ORDER.indexOf(a.getAttribute('data-id')) - ORDER.indexOf(b.getAttribute('data-id'));
        });
      }
      list.forEach(function (card) { grid.appendChild(card); });
      var hidden = 0;
      cards.forEach(function (card, i) {
        var show = list.indexOf(card) !== -1 && list.indexOf(card) < visible;
        card.classList.toggle('is-hidden', !show);
        if (list.indexOf(card) !== -1 && !show) { hidden++; }
      });
      if (moreBtn) { moreBtn.hidden = hidden === 0; }
      if (emptyBox) { emptyBox.hidden = list.length > 0; }
      if (resultOut) {
        resultOut.textContent = list.length === 0 ? 'No products' : 'Showing ' + Math.min(visible, list.length) + ' of ' + list.length + ' products';
      }
    }

    if (catSel) { catSel.addEventListener('change', function () { visible = PAGE_SIZE; apply(); }); }
    if (priceRange && priceOut) {
      priceRange.addEventListener('input', function () {
        priceOut.textContent = 'Up to ' + money(Number(priceRange.value));
        visible = PAGE_SIZE;
        apply();
      });
    }
    if (ratingSel) { ratingSel.addEventListener('change', function () { visible = PAGE_SIZE; apply(); }); }
    if (sortSel) { sortSel.addEventListener('change', apply); }
    if (searchInput) {
      searchInput.addEventListener('input', function () { visible = PAGE_SIZE; apply(); });
    }
    if (moreBtn) {
      moreBtn.addEventListener('click', function () {
        visible = cards.length;
        apply();
      });
    }
    if (resetBtn) {
      resetBtn.addEventListener('click', function () {
        if (catSel) { catSel.value = 'all'; }
        if (priceRange) { priceRange.value = priceRange.max; if (priceOut) { priceOut.textContent = 'Up to ' + money(Number(priceRange.value)); } }
        if (ratingSel) { ratingSel.value = '0'; }
        if (sortSel) { sortSel.value = 'featured'; }
        if (searchInput) { searchInput.value = ''; }
        visible = PAGE_SIZE;
        apply();
      });
    }
    /* category tiles drive the select */
    $$('[data-cat-link]').forEach(function (tile) {
      tile.addEventListener('click', function (event) {
        event.preventDefault();
        if (catSel) { catSel.value = tile.getAttribute('data-cat-link'); }
        visible = PAGE_SIZE;
        apply();
        var target = document.getElementById('catalog');
        if (target) { window.scrollTo({ top: target.getBoundingClientRect().top + window.pageYOffset - 74, behavior: 'smooth' }); }
      });
    });
    /* quick add buttons on cards */
    grid.addEventListener('click', function (event) {
      var btn = event.target.closest('[data-add]');
      if (!btn) { return; }
      addToCart(btn.getAttribute('data-add'), 1);
    });
    /* deep link: sub_id_5 arrives through <body data-product> */
    var deepId = body.getAttribute('data-product') || '';
    if (deepId && deepId.indexOf('{') === -1) {
      visible = cards.length; /* show everything, then scroll to the item */
    }
    apply();
    if (deepId && PRODUCTS[deepId]) {
      setTimeout(function () {
        var card = grid.querySelector('[data-id="' + deepId + '"]');
        if (card) {
          card.classList.add('is-highlighted');
          window.scrollTo({ top: card.getBoundingClientRect().top + window.pageYOffset - 110, behavior: 'smooth' });
          toast('Here is the pick from the review: ' + PRODUCTS[deepId].name);
        }
      }, 400);
    }
  }

  /* ---- 7. Product page ----------------------------------------- */
  function starRowHtml(rating) {
    var full = Math.round(rating);
    var out = '';
    for (var i = 1; i <= 5; i++) {
      out += '<svg class="icon' + (i <= full ? ' is-on' : '') + '" aria-hidden="true"><use href="#i-star"></use></svg>';
    }
    return out;
  }

  function renderProduct() {
    var root = $('#product-root');
    if (!root) { return; }
    var id = 'p1';
    var match = (location.search || '').match(/[?&]id=([a-z0-9]+)/i);
    if (match && PRODUCTS[match[1]]) { id = match[1]; }
    var p = PRODUCTS[id];
    document.title = p.name + ' - Cartwell';

    var gal = ['prod-' + id, 'prod-' + id + '-2', 'prod-' + id + '-3', 'life-' + p.cat];
    var alt = [p.name, p.name + ' - detail view', p.name + ' - close-up', CAT_NAMES[p.cat] + ' at home'];
    $('#gallery-main').src = 'assets/img/' + gal[0] + '.webp';
    $('#gallery-main').alt = alt[0];
    var thumbs = $('#gallery-thumbs');
    thumbs.innerHTML = gal.map(function (g, i) {
      return '<button type="button" class="thumb' + (i === 0 ? ' is-active' : '') + '" data-index="' + i + '" aria-label="Photo ' + (i + 1) + ' of 4">' +
        '<img src="assets/img/' + g + '.webp" alt="" width="600" height="450" loading="lazy"></button>';
    }).join('');
    thumbs.addEventListener('click', function (event) {
      var btn = event.target.closest('.thumb');
      if (!btn) { return; }
      var i = Number(btn.getAttribute('data-index'));
      $('#gallery-main').src = 'assets/img/' + gal[i] + '.webp';
      $('#gallery-main').alt = alt[i];
      $$('.thumb', thumbs).forEach(function (t) { t.classList.toggle('is-active', t === btn); });
    });

    var off = Math.round((1 - p.price / p.old) * 100);
    $('#product-breadcrumb-cat').textContent = CAT_NAMES[p.cat];
    $('#product-name').textContent = p.name;
    $('#product-rating-num').textContent = p.rating.toFixed(1);
    $('#product-rating-count').textContent = p.count.toLocaleString('en-US') + ' reviews';
    $('#product-stars').innerHTML = starRowHtml(p.rating) ;
    $('#product-badge').textContent = '-' + off + '%';
    $('#product-price-old').textContent = money(p.old);
    $('#product-price').textContent = money(p.price);
    $('#sticky-price').textContent = money(p.price);
    $('#product-blurb').textContent = p.blurb;
    $('#product-desc').textContent = p.desc;
    $('#product-desc2').textContent = p.desc2;
    $('#specs-body').innerHTML = p.specs.map(function (row) {
      return '<tr><th scope="row">' + row[0] + '</th><td>' + row[1] + '</td></tr>';
    }).join('');
    $('#variant-label').textContent = 'Option: ' + p.variants[0];
    var variantBox = $('#variants');
    variantBox.innerHTML = p.variants.map(function (v, i) {
      return '<button type="button" class="variant' + (i === 0 ? ' is-active' : '') + '" data-variant="' + v + '">' + v + '</button>';
    }).join('');
    variantBox.addEventListener('click', function (event) {
      var btn = event.target.closest('.variant');
      if (!btn) { return; }
      $$('.variant', variantBox).forEach(function (v) { v.classList.toggle('is-active', v === btn); });
      $('#variant-label').textContent = 'Option: ' + btn.getAttribute('data-variant');
    });
    var qtyInput = $('#qty');
    $('#qty-minus').addEventListener('click', function () {
      qtyInput.value = String(Math.max(1, Number(qtyInput.value) - 1));
    });
    $('#qty-plus').addEventListener('click', function () {
      qtyInput.value = String(Math.min(9, Number(qtyInput.value) + 1));
    });
    $('#add-to-cart').addEventListener('click', function () {
      addToCart(id, Number(qtyInput.value));
    });
    $('#buy-now').addEventListener('click', function () {
      addToCart(id, Number(qtyInput.value), true);
      location.href = 'cart.html';
    });
    $('#sticky-add').addEventListener('click', function () {
      addToCart(id, Number(qtyInput.value));
    });

    /* reviews */
    var revList = $('#review-list');
    revList.innerHTML = p.reviews.map(function (r) {
      var photo = r.photo
        ? '<img src="assets/img/' + r.photo + '.webp" alt="Customer photo of the ' + p.name + '" width="600" height="450" loading="lazy">'
        : '';
      return '<li class="review">' +
        '<span class="avatar" aria-hidden="true">' + initials(r.name) + '</span>' +
        '<div class="review-main">' +
        '<p class="review-head"><strong>' + r.name + '</strong>' +
        '<span class="review-stars">' + starRowHtml(r.stars) + '</span>' +
        '<time datetime="' + r.date + '">' + dateLabel(r.date) + '</time></p>' +
        '<p class="review-text">' + r.text + '</p>' +
        (photo ? '<div class="review-photo">' + photo + '</div>' : '') +
        '</div></li>';
    }).join('');
    $('#review-summary').textContent = p.rating.toFixed(1) + ' out of 5, based on ' + p.count.toLocaleString('en-US') + ' store reviews.';

    /* related: same category first, then nearest others */
    var rel = ORDER.filter(function (x) { return x !== id && PRODUCTS[x].cat === p.cat; });
    ORDER.forEach(function (x) { if (x !== id && rel.indexOf(x) === -1 && rel.length < 4) { rel.push(x); } });
    rel = rel.slice(0, 4);
    $('#related-grid').innerHTML = rel.map(function (x) {
      var r = PRODUCTS[x];
      var roff = Math.round((1 - r.price / r.old) * 100);
      return '<article class="card" data-id="' + x + '">' +
        '<a class="card-media" href="product.html?id=' + x + '">' +
        '<img src="assets/img/prod-' + x + '.webp" alt="' + r.name + '" width="600" height="600" loading="lazy">' +
        '<span class="card-badge">-' + roff + '%</span></a>' +
        '<div class="card-body"><h3><a href="product.html?id=' + x + '">' + r.name + '</a></h3>' +
        '<p class="card-rating"><svg class="icon is-on" aria-hidden="true"><use href="#i-star"></use></svg>' +
        r.rating.toFixed(1) + ' <span>(' + r.count.toLocaleString('en-US') + ')</span></p>' +
        '<p class="card-price"><s>' + money(r.old) + '</s> <strong>' + money(r.price) + '</strong></p>' +
        '<div class="card-actions"><button type="button" class="btn btn-small" data-add="' + x + '">Add</button>' +
        '<a class="btn btn-ghost btn-small" href="product.html?id=' + x + '">Details</a></div>' +
        '</div></article>';
    }).join('');
    $('#related-grid').addEventListener('click', function (event) {
      var btn = event.target.closest('[data-add]');
      if (btn) { addToCart(btn.getAttribute('data-add'), 1); }
    });
  }

  /* ---- 8. Tabs --------------------------------------------------- */
  function initTabs() {
    var bar = $('#tab-bar');
    if (!bar) { return; }
    bar.addEventListener('click', function (event) {
      var btn = event.target.closest('[data-tab]');
      if (!btn) { return; }
      $$('[data-tab]', bar).forEach(function (t) {
        var on = t === btn;
        t.classList.toggle('is-active', on);
        t.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      $$('.tab-panel').forEach(function (panel) {
        panel.hidden = panel.id !== btn.getAttribute('data-tab');
      });
    });
  }

  /* ---- 9. Cart page ----------------------------------------------- */
  function cartTotals(cart, promoRate, express) {
    var items = 0, subtotal = 0;
    Object.keys(cart).forEach(function (id) {
      items += cart[id];
      subtotal += cart[id] * PRODUCTS[id].price;
    });
    var discount = subtotal * promoRate;
    var goods = subtotal - discount;
    var shipping = items === 0 ? 0 : (express ? EXPRESS : (goods >= FREE_SHIP ? 0 : SHIP_COST));
    return { items: items, subtotal: subtotal, discount: discount, shipping: shipping, total: goods + shipping };
  }

  function initCartPage() {
    var listEl = $('#cart-items');
    if (!listEl) { return; }
    var promoInput = $('#promo-input');
    var promoBtn = $('#promo-apply');
    var promoState = $('#promo-state');
    var promoRate = 0;

    function render() {
      var cart = readCart();
      var ids = Object.keys(cart);
      if (ids.length === 0) {
        $('#cart-empty').hidden = false;
        $('#cart-filled').hidden = true;
        return;
      }
      $('#cart-empty').hidden = true;
      $('#cart-filled').hidden = false;
      listEl.innerHTML = ids.map(function (id) {
        var p = PRODUCTS[id];
        return '<li class="cart-row" data-row="' + id + '">' +
          '<a class="cart-media" href="product.html?id=' + id + '">' +
          '<img src="assets/img/prod-' + id + '.webp" alt="' + p.name + '" width="600" height="600" loading="lazy"></a>' +
          '<div class="cart-info"><h3><a href="product.html?id=' + id + '">' + p.name + '</a></h3>' +
          '<p class="cart-unit">' + money(p.price) + ' each</p>' +
          '<div class="qty"><button type="button" class="qty-btn" data-dec="' + id + '" aria-label="Decrease quantity">-</button>' +
          '<span class="qty-num" aria-label="Quantity">' + cart[id] + '</span>' +
          '<button type="button" class="qty-btn" data-inc="' + id + '" aria-label="Increase quantity">+</button>' +
          '<button type="button" class="cart-remove" data-remove="' + id + '">Remove</button></div></div>' +
          '<p class="cart-line-total">' + money(cart[id] * p.price) + '</p></li>';
      }).join('');
      var express = false;
      var shipChecked = document.querySelector('input[name="ship"]:checked');
      if (shipChecked) { express = shipChecked.value === 'express'; }
      var t = cartTotals(cart, promoRate, express);
      $('#sum-items').textContent = String(t.items);
      $('#sum-goods').textContent = money(t.subtotal - t.discount);
      $('#sum-discount').textContent = t.discount > 0 ? '-' + money(t.discount) : money(0);
      $('#sum-ship').textContent = t.shipping === 0 ? 'Free' : money(t.shipping);
      $('#sum-total').textContent = money(t.total);
    }

    listEl.addEventListener('click', function (event) {
      var btn = event.target.closest('button');
      if (!btn) { return; }
      var cart = readCart();
      var inc = btn.getAttribute('data-inc'), dec = btn.getAttribute('data-dec'), rem = btn.getAttribute('data-remove');
      if (inc && cart[inc]) { cart[inc] = Math.min(9, cart[inc] + 1); }
      if (dec && cart[dec]) { cart[dec] -= 1; if (cart[dec] <= 0) { delete cart[dec]; } }
      if (rem) { delete cart[rem]; }
      writeCart(cart);
      render();
    });
    $$('input[name="ship"]').forEach(function (radio) {
      radio.addEventListener('change', render);
    });
    if (promoBtn) {
      promoBtn.addEventListener('click', function () {
        var code = (promoInput.value || '').trim().toUpperCase();
        if (!code) {
          promoState.textContent = 'Enter a code first.';
          promoState.className = 'field-hint is-error';
          return;
        }
        if (PROMO[code]) {
          promoRate = PROMO[code];
          promoState.textContent = 'Code ' + code + ' applied: ' + Math.round(PROMO[code] * 100) + '% off the items.';
          promoState.className = 'field-hint is-ok';
          promoInput.readOnly = true;
        } else {
          promoRate = 0;
          promoState.textContent = 'Code ' + code + ' is not valid for this store.';
          promoState.className = 'field-hint is-error';
        }
        render();
      });
    }

    /* checkout validation and submit */
    var form = $('#checkout-form');
    function setError(name, text) {
      var out = $('#err-' + name);
      if (out) { out.textContent = text || ''; }
    }
    function validate(data) {
      var ok = true;
      var need = [['email', 'email'], ['fname', 'name'], ['lname', 'name'], ['phone', 'phone'],
        ['street', 'text'], ['city', 'text'], ['zip', 'zip'], ['country', 'select']];
      need.forEach(function (pair) {
        var field = pair[0], kind = pair[1];
        var value = (data[field] || '').trim();
        var bad = '';
        if (!value) { bad = 'This field is required.'; }
        else if (kind === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value)) { bad = 'Enter a valid email address.'; }
        else if (kind === 'phone' && value.replace(/[^\d]/g, '').length < 7) { bad = 'Enter at least 7 digits.'; }
        else if (kind === 'zip' && !/^[A-Za-z0-9][A-Za-z0-9\s-]{2,9}$/.test(value)) { bad = 'Enter a valid postcode.'; }
        if (bad) { ok = false; }
        setError(field, bad);
      });
      if (!data.consent) {
        setError('consent', 'Please accept the terms to place the order.');
        ok = false;
      } else { setError('consent', ''); }
      return ok;
    }
    if (form) {
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        var data = {};
        $$('input, select', form).forEach(function (el) {
          if (el.type === 'radio') { if (el.checked) { data[el.name] = el.value; } }
          else if (el.type === 'checkbox') { data[el.name] = el.checked; }
          else { data[el.name] = el.value; }
        });

        var cart = readCart();
        var t = cartTotals(cart, promoRate, data.ship === 'express');
        if (!validate(data)) {
          toast('Check the highlighted fields before placing the order.');
          return;
        }
        var payload = {
          contact: { email: data.email, first_name: data.fname, last_name: data.lname, phone: data.phone },
          address: { street: data.street, city: data.city, zip: data.zip, country: data.country },
          shipping: data.ship, payment: data.pay,
          items: Object.keys(cart).map(function (id) { return { id: id, qty: cart[id], price: PRODUCTS[id].price }; }),
          totals: t
        };
        /* Integration point: send the payload to a CRM, a network endpoint
           or order.php here. The static template only stores it locally. */
        submitLead(payload, function () {
          var order = {
            number: 'CW-' + String(Date.now()).slice(-8),
            items: payload.items, totals: t,
            ship: data.ship, pay: data.pay,
            name: data.fname
          };
          localStorage.setItem(ORDER_KEY, JSON.stringify(order));
          localStorage.setItem(CART_KEY, '{}');
          location.href = 'thanks.html';
        });
      });
      /* clear errors while typing */
      form.addEventListener('input', function (event) {
        var el = event.target;
        if (el.name && $('#err-' + el.name)) { setError(el.name, ''); }
      });
    }
    render();
  }

  /* ---- 10. Lead handoff -------------------------------------------
     Single integration point. A real deployment would post the payload
     to a CRM, a network endpoint or order.php. The static template
     confirms locally after a short pause. */
  function submitLead(payload, done) {
    setTimeout(done, 400);
  }

  /* ---- 11. Thanks page --------------------------------------------- */
  function initThanks() {
    var box = $('#order-box');
    if (!box) { return; }
    var order = null;
    try { order = JSON.parse(localStorage.getItem(ORDER_KEY) || 'null'); } catch (e) { order = null; }
    if (order) {
      $('#order-number').textContent = order.number;
      $('#order-items').innerHTML = order.items.map(function (row) {
        var p = PRODUCTS[row.id];
        return '<li><span>' + p.name + ' x ' + row.qty + '</span><span>' + money(row.qty * row.price) + '</span></li>';
      }).join('');
      $('#order-goods').textContent = money(order.totals.subtotal - order.totals.discount);
      $('#order-discount').textContent = order.totals.discount > 0 ? '-' + money(order.totals.discount) : money(0);
      $('#order-ship').textContent = order.totals.shipping === 0 ? 'Free' : money(order.totals.shipping);
      $('#order-total').textContent = money(order.totals.total);
      $('#order-methods').textContent = (order.ship === 'express' ? 'Express delivery' : 'Standard delivery') +
        ', payment by ' + (order.pay === 'cod' ? 'cash on delivery' : (order.pay === 'card' ? 'card on delivery' : 'bank transfer'));
      $('#order-greeting').textContent = 'Thanks' + (order.name ? ', ' + order.name : '') + '. Your order is confirmed.';
    } else {
      $('#order-greeting').textContent = 'Your order is confirmed.';
      $('#order-number').textContent = 'CW-' + String(Date.now()).slice(-8);
    }
  }



  /* ---- 13. Init ------------------------------------------------------ */
  initHeader();
  initCatalog();
  initTabs();
  initCartPage();
  initThanks();
  if (page === 'product') { renderProduct(); }
  updateCartCount();
})();
