/*!
 * Orbitra Conversion Popup — the client half of the "Conversion popups"
 * plugin (Settings → Plugins). One file, three delivery channels:
 *
 *   1. Tracker-served landings (/lander/, show_html, local) — the tracker
 *      injects <script src="/popup.js" data-orbitra-popup="{config}">.
 *   2. External sites with tracking.js or kclient.js — the script reads
 *      info.popup from the Click API response and appends the same tag.
 *   3. External sites with kclient.php — echo $client->popupScript().
 *
 * The config rides the data attribute: the server already decided THIS click
 * gets a popup (bots and safe-page visitors never load this file at all).
 * The client adds the behavioural half: delay, two distinct activity types
 * (one of them pointer/touch — scroll or keyboard alone never qualify),
 * scroll depth and desktop exit-intent, plus once-per-N-hours frequency.
 *
 * Rendering is isolated in a Shadow DOM (so landing CSS cannot break the
 * popup), locks background page scroll (including iOS Safari), never interrupts
 * active form input, and supports RTL languages automatically.
 *
 * The offer button is the tracker's signed landing→offer transition, so a
 * popup press completes the funnel like any CTA: offer_at, conversions and
 * the popup CTR metric all land on the same click.
 */
(function () {
    'use strict';

    if (window.__orbitraPopup) { return; }
    window.__orbitraPopup = true;

    // === Text packs =========================================================
    // 7 verticals × 29 languages. {amount} {currency} {country} are macros;
    // amounts are per-vertical defaults the operator can override in
    // settings. `money: true` packs quote {amount} in US dollars and get it
    // converted to the visitor's currency (geo.rate, rounded to a "nice"
    // number) — 250 must not become "250 ₫". The others quote a percentage.
    // An unknown visitor language falls back to English.
    var TEXTS = {
        neutral: {
            amount: 100,
            money: true,
            en: { title: ["Wait — a bonus is available", "Before you go: a {amount} {currency} bonus"], text: "New visitors can get a {amount} {currency} bonus. Take a look before you leave.", button: "See the bonus" },
            ru: { title: ["Подождите — для вас есть бонус", "Перед уходом: бонус {amount} {currency}"], text: "Новым посетителям доступен бонус {amount} {currency}. Загляните, прежде чем уйти.", button: "Посмотреть бонус" },
            es: { title: ["Espera — hay un bono disponible", "Antes de irte: un bono de {amount} {currency}"], text: "Los nuevos visitantes pueden obtener un bono de {amount} {currency}. Échale un vistazo antes de irte.", button: "Ver el bono" },
            pt: { title: ["Espere — há um bônus disponível", "Antes de sair: um bônus de {amount} {currency}"], text: "Novos visitantes podem receber um bônus de {amount} {currency}. Dê uma olhada antes de sair.", button: "Ver o bônus" },
            fr: { title: ["Attendez — un bonus est disponible", "Avant de partir : un bonus de {amount} {currency}"], text: "Les nouveaux visiteurs peuvent obtenir un bonus de {amount} {currency}. Jetez un œil avant de partir.", button: "Voir le bonus" },
            de: { title: ["Moment — ein Bonus ist verfügbar", "Bevor Sie gehen: {amount} {currency} Bonus"], text: "Neue Besucher können einen Bonus von {amount} {currency} erhalten. Schauen Sie kurz rein, bevor Sie gehen.", button: "Bonus ansehen" },
            it: { title: ["Aspetta — c’è un bonus disponibile", "Prima di andare: un bonus di {amount} {currency}"], text: "I nuovi visitatori possono ottenere un bonus di {amount} {currency}. Dai un’occhiata prima di uscire.", button: "Vedi il bonus" },
            pl: { title: ["Chwileczkę — czeka bonus", "Zanim wyjdziesz: bonus {amount} {currency}"], text: "Nowi odwiedzający mogą otrzymać bonus {amount} {currency}. Zobacz, zanim wyjdziesz.", button: "Zobacz bonus" },
            tr: { title: ["Bekle — bir bonus var", "Ayrılmadan önce: {amount} {currency} bonus"], text: "Yeni ziyaretçiler {amount} {currency} bonus alabilir. Ayrılmadan önce bir göz at.", button: "Bonusu gör" },
            uk: { title: ["Зачекайте — для вас є бонус", "Перед тим як піти: бонус {amount} {currency}"], text: "Новим відвідувачам доступний бонус {amount} {currency}. Загляньте, перш ніж піти.", button: "Переглянути бонус" },
            zh: { title: ["等一下——有一份奖励", "离开前：{amount} {currency} 奖励"], text: "新访客可获得 {amount} {currency} 奖励，离开前不妨看看。", button: "查看奖励" },
            ar: { title: ["انتظر — لديك مكافأة متاحة", "قبل أن تغادر: مكافأة {amount} {currency}"], text: "يمكن للزوار الجدد الحصول على مكافأة {amount} {currency}. ألقِ نظرة قبل المغادرة.", button: "عرض المكافأة" },
            he: { title: ["רגע — מחכה לך בונוס", "לפני שעוזבים: בונוס של {amount} {currency}"], text: "מבקרים חדשים יכולים לקבל בונוס של {amount} {currency}. שווה להציץ לפני שיוצאים.", button: "לצפייה בבונוס" },
            hi: { title: ["रुकिए — आपके लिए बोनस उपलब्ध है", "जाने से पहले: {amount} {currency} का बोनस"], text: "नए विज़िटर्स को {amount} {currency} तक का बोनस मिल सकता है। जाने से पहले ज़रूर देखें।", button: "बोनस देखें" },
            id: { title: ["Tunggu — ada bonus tersedia", "Sebelum pergi: bonus {amount} {currency}"], text: "Pengunjung baru bisa mendapatkan bonus {amount} {currency}. Cek dulu sebelum keluar.", button: "Lihat bonus" },
            vi: { title: ["Khoan đã — có ưu đãi dành cho bạn", "Trước khi rời đi: thưởng {amount} {currency}"], text: "Khách mới có thể nhận thưởng {amount} {currency}. Xem ngay trước khi rời trang.", button: "Xem ưu đãi" },
            th: { title: ["เดี๋ยวก่อน — มีโบนัสสำหรับคุณ", "ก่อนออกไป: โบนัส {amount} {currency}"], text: "ผู้เข้าชมใหม่สามารถรับโบนัส {amount} {currency} ลองดูก่อนออกจากหน้านี้", button: "ดูโบนัส" },
            ko: { title: ["잠깐만요 — 보너스가 준비되어 있어요", "떠나기 전에: {amount} {currency} 보너스"], text: "신규 방문자는 {amount} {currency} 보너스를 받을 수 있어요. 나가기 전에 확인해 보세요.", button: "보너스 보기" },
            ja: { title: ["お待ちください — 特典があります", "離れる前に：{amount} {currency} ボーナス"], text: "初めての方に {amount} {currency} のボーナスをご用意しています。ぜひご確認ください。", button: "特典を見る" },
            ro: { title: ["Așteaptă — ai un bonus disponibil", "Înainte să pleci: bonus de {amount} {currency}"], text: "Vizitatorii noi pot primi un bonus de {amount} {currency}. Aruncă o privire înainte să ieși.", button: "Vezi bonusul" },
            cs: { title: ["Počkejte — čeká na vás bonus", "Než odejdete: bonus {amount} {currency}"], text: "Noví návštěvníci mohou získat bonus {amount} {currency}. Podívejte se, než odejdete.", button: "Zobrazit bonus" },
            hu: { title: ["Várj — bónusz vár rád", "Mielőtt kilépsz: {amount} {currency} bónusz"], text: "Az új látogatók {amount} {currency} bónuszt kaphatnak. Nézd meg, mielőtt távozol.", button: "Bónusz megtekintése" },
            nl: { title: ["Wacht — er is een bonus beschikbaar", "Voordat je gaat: {amount} {currency} bonus"], text: "Nieuwe bezoekers kunnen een bonus van {amount} {currency} ontvangen. Bekijk het even voordat je vertrekt.", button: "Bekijk bonus" },
            sv: { title: ["Vänta — en bonus finns tillgänglig", "Innan du går: {amount} {currency} bonus"], text: "Nya besökare kan få en bonus på {amount} {currency}. Ta en titt innan du lämnar sidan.", button: "Se bonusen" },
            el: { title: ["Περίμενε — υπάρχει διαθέσιμο μπόνους", "Πριν φύγεις: μπόνους {amount} {currency}"], text: "Οι νέοι επισκέπτες μπορούν να λάβουν μπόνους {amount} {currency}. Ρίξε μια ματιά πριν φύγεις.", button: "Δες το μπόνους" },
            bg: { title: ["Изчакайте — има бонус за вас", "Преди да излезете: бонус {amount} {currency}"], text: "Новите посетители могат да получат бонус от {amount} {currency}. Погледнете преди да напуснете.", button: "Виж бонуса" },
            kk: { title: ["Күте тұрыңыз — сізге бонус бар", "Кетпес бұрын: {amount} {currency} бонус"], text: "Жаңа келушілерге {amount} {currency} бонус қолжетімді. Шықпас бұрын қарап шығыңыз.", button: "Бонусты көру" },
            uz: { title: ["Shoshilmang — siz uchun bonus bor", "Ketishdan oldin: {amount} {currency} bonus"], text: "Yangi tashrif buyuruvchilar {amount} {currency} bonus olishlari mumkin. Chiqishdan oldin ko‘rib chiqing.", button: "Bonusni ko‘rish" },
            az: { title: ["Gözləyin — sizin üçün bonus var", "Çıxmazdan əvvəl: {amount} {currency} bonus"], text: "Yeni ziyarətçilər {amount} {currency} bonus əldə edə bilərlər. Çıxmazdan əvvəl baxın.", button: "Bonusa bax" }
        },
        gambling: {
            amount: 250,
            money: true,
            en: { title: ['Your welcome pack is waiting', 'Free spins — one tap away'], text: 'Register in under a minute and get a {amount} {currency} bonus plus free spins on your first deposit.', button: 'Play now' },
            ru: { title: ['Ваш приветственный пакет ждёт', 'Фриспины — в одном клике'], text: 'Регистрация за минуту — и на первый депозит вы получите бонус {amount} {currency} и фриспины.', button: 'Играть' },
            es: { title: ['Tu paquete de bienvenida te espera', 'Giros gratis a un toque'], text: 'Regístrate en menos de un minuto y recibe un bono de {amount} {currency} más giros gratis en tu primer depósito.', button: 'Jugar ya' },
            pt: { title: ['Seu pacote de boas-vindas espera', 'Rodadas grátis a um toque'], text: 'Cadastre-se em menos de um minuto e ganhe um bônus de {amount} {currency} e rodadas grátis no primeiro depósito.', button: 'Jogar agora' },
            fr: { title: ['Votre pack de bienvenue attend', 'Des tours gratuits à un clic'], text: "Inscrivez-vous en moins d'une minute et recevez un bonus de {amount} {currency} plus des tours gratuits sur votre premier dépôt.", button: 'Jouer' },
            de: { title: ['Ihr Willkommenspaket wartet', 'Freispiele — ein Klick entfernt'], text: 'Registrieren Sie sich in unter einer Minute und erhalten Sie einen Bonus von {amount} {currency} plus Freispiele auf die erste Einzahlung.', button: 'Jetzt spielen' },
            it: { title: ['Il tuo pacchetto di benvenuto aspetta', 'Giri gratis a un tocco'], text: 'Registrati in meno di un minuto e ottieni un bonus di {amount} {currency} più giri gratuiti sul primo deposito.', button: 'Gioca ora' },
            pl: { title: ['Twój pakiet powitalny czeka', 'Darmowe spiny — jedno dotknięcie'], text: 'Zarejestruj się w niecałą minutę i otrzymaj bonus {amount} {currency} oraz darmowe spiny do pierwszego depozytu.', button: 'Zagraj teraz' },
            tr: { title: ['Hoş geldin paketin seni bekliyor', 'Bedava dönüşler bir dokunuş ötede'], text: 'Bir dakikadan kısa sürede kayıt ol, ilk yatırımına {amount} {currency} bonus ve bedava dönüşler kazan.', button: 'Hemen oyna' },
            uk: { title: ['Ваш вітальний пакет чекає', 'Фріспіни — за один клік'], text: 'Реєстрація за хвилину — і на перший депозит ви отримаєте бонус {amount} {currency} та фріспіни.', button: 'Грати' },
            zh: { title: ['您的新手礼包在等你', '免费旋转——一键即得'], text: '一分钟内注册，首存即获 {amount} {currency} 奖励和免费旋转。', button: '立即游戏' },
            ar: { title: ['باقة الترحيب بانتظارك', 'لفّات مجانية بضغطة واحدة'], text: 'سجّل خلال دقيقة واحصل على مكافأة {amount} {currency} بالإضافة إلى لفّات مجانية مع أول إيداع.', button: 'العب الآن' },
            he: { title: ['חבילת הפתיחה שלך מחכה', 'ספינים חינם במרחק קליק'], text: 'הירשם תוך פחות מדקה וקבל בונוס של {amount} {currency} וספינים חינם בהפקדה הראשונה.', button: 'שחק עכשיו' },
            hi: { title: ['आपका वेलकम पैक तैयार है', 'फ्री स्पिन्स — बस एक टैप दूर'], text: 'एक मिनट से कम में रजिस्टर करें और पहले डिपॉज़िट पर {amount} {currency} बोनस व फ्री स्पिन्स पाएं।', button: 'अभी खेलें' },
            id: { title: ['Paket sambutanmu sudah siap', 'Putaran gratis tinggal satu klik'], text: 'Daftar kurang dari semenit dan dapatkan bonus {amount} {currency} plus putaran gratis di deposit pertama.', button: 'Main sekarang' },
            vi: { title: ['Gói chào mừng đang chờ bạn', 'Vòng quay miễn phí chỉ một chạm'], text: 'Đăng ký chưa đầy 1 phút để nhận thưởng {amount} {currency} cùng vòng quay miễn phí cho lần nạp đầu.', button: 'Chơi ngay' },
            th: { title: ['แพ็กเกจต้อนรับรอคุณอยู่', 'ฟรีสปินแค่คลิกเดียว'], text: 'สมัครภายในหนึ่งนาที รับโบนัส {amount} {currency} พร้อมฟรีสปินสำหรับการฝากครั้งแรก', button: 'เล่นเลย' },
            ko: { title: ['웰컴 패키지가 기다리고 있어요', '무료 스핀 — 한 번의 탭으로'], text: '1분 만에 가입하고 첫 입금 시 {amount} {currency} 보너스와 무료 스핀을 받아보세요.', button: '지금 플레이' },
            ja: { title: ['ウェルカムパックをご用意', 'フリースピンを今すぐ獲得'], text: '1分以内の登録で、初回入金時に {amount} {currency} ボーナス＋フリースピンを進呈。', button: '今すぐプレイ' },
            ro: { title: ['Pachetul tău de bun venit te așteaptă', 'Rotiri gratuite la un click'], text: 'Înregistrează-te într-un minut și primești bonus {amount} {currency} plus rotiri gratuite la prima depunere.', button: 'Joacă acum' },
            cs: { title: ['Váš uvítací balíček čeká', 'Volná zatočení na jedno kliknutí'], text: 'Zaregistrujte se za minutu a získejte bonus {amount} {currency} a volná zatočení k prvnímu vkladu.', button: 'Hrát hned' },
            hu: { title: ['Az üdvözlő csomagod már vár', 'Ingyen pörgetések egy kattintásra'], text: 'Regisztrálj egy perc alatt, és szerezz {amount} {currency} bónuszt plusz ingyen pörgetéseket az első befizetésre.', button: 'Játék most' },
            nl: { title: ['Je welkomstpakket staat klaar', 'Gratis spins met één tik'], text: 'Registreer binnen een minuut en ontvang {amount} {currency} bonus plus gratis spins bij je eerste storting.', button: 'Nu spelen' },
            sv: { title: ['Ditt välkomstpaket väntar', 'Free spins ett klick bort'], text: 'Registrera dig på under en minut och få {amount} {currency} i bonus plus free spins vid första insättningen.', button: 'Spela nu' },
            el: { title: ['Το πακέτο καλωσορίσματος σε περιμένει', 'Δωρεάν περιστροφές με ένα πάτημα'], text: 'Κάνε εγγραφή σε λιγότερο από ένα λεπτό και πάρε μπόνους {amount} {currency} και δωρεάν περιστροφές στην πρώτη κατάθεση.', button: 'Παίξε τώρα' },
            bg: { title: ['Вашият начален пакет ви очаква', 'Безплатни завъртания с един клик'], text: 'Регистрирайте се за минута и вземете бонус {amount} {currency} плюс безплатни завъртания при първи депозит.', button: 'Играй сега' },
            kk: { title: ['Сәлемдесу пакеті сізді күтуде', 'Фриспиндер — бір басуда'], text: 'Бір минутта тіркеліп, алғашқы депозитке {amount} {currency} бонус және фриспиндер алыңыз.', button: 'Ойнау' },
            uz: { title: ['Xush kelibsiz paketingiz tayyor', 'Frispinlar — bir bosishda'], text: 'Bir daqiqada ro‘yxatdan o‘ting va birinchi depozitga {amount} {currency} bonus hamda frispinlar oling.', button: 'Hozir o‘ynash' },
            az: { title: ['Xoş gəldin paketiniz hazırdır', 'Frispinlər — bir toxunuşda'], text: 'Bir dəqiqəyə qeydiyyatdan keçin və ilk depozitə {amount} {currency} bonus və frispinlər qazanın.', button: 'İndi oyna' }
        },
        betting: {
            amount: 100,
            money: true,
            en: { title: ['Free bet: {amount} {currency}', "Don't leave your free bet unused"], text: 'Sign up and place your first bet with a {amount} {currency} free bet — the stake is on us, win or lose.', button: 'Place a bet' },
            ru: { title: ['Фрибет на {amount} {currency}', 'Не оставляйте фрибет неиспользованным'], text: 'Регистрируйтесь и ставьте первую ставку фрибетом {amount} {currency} — ставка за наш счёт, выигрыш ваш.', button: 'Сделать ставку' },
            es: { title: ['Apuesta gratis: {amount} {currency}', 'No dejes tu apuesta gratis sin usar'], text: 'Regístrate y haz tu primera apuesta con una apuesta gratis de {amount} {currency} — la arriesgamos nosotros.', button: 'Apostar ya' },
            pt: { title: ['Aposta grátis: {amount} {currency}', 'Não deixe sua aposta grátis sem usar'], text: 'Cadastre-se e faça sua primeira aposta com uma aposta grátis de {amount} {currency} — o risco é nosso.', button: 'Apostar agora' },
            fr: { title: ['Pari gratuit : {amount} {currency}', "N'oubliez pas votre pari gratuit"], text: 'Inscrivez-vous et placez votre premier pari avec un pari gratuit de {amount} {currency} — le risque est pour nous.', button: 'Parier' },
            de: { title: ['Freiwette: {amount} {currency}', 'Lassen Sie Ihre Freiwette nicht liegen'], text: 'Registrieren Sie sich und platzieren Sie Ihre erste Wette mit einer {amount} {currency} Freiwette — das Risiko liegt bei uns.', button: 'Jetzt wetten' },
            it: { title: ['Scommessa gratis: {amount} {currency}', 'Non lasciare la tua scommessa gratis'], text: 'Registrati e piazza la tua prima scommessa con una scommessa gratis di {amount} {currency} — il rischio è nostro.', button: 'Scommetti ora' },
            pl: { title: ['Darmowy zakład: {amount} {currency}', 'Nie zostawiaj darmowego zakładu'], text: 'Zarejestruj się i postaw pierwszy kupon z darmowym zakładem {amount} {currency} — ryzyko bierzemy na siebie.', button: 'Obstaw teraz' },
            tr: { title: ['Ücretsiz kupon: {amount} {currency}', 'Ücretsiz kuponunu kullanmadan gitme'], text: 'Kayıt ol ve ilk bahsini {amount} {currency} ücretsiz kuponla oyna — risk bizde, kazanç senin.', button: 'Bahis yap' },
            uk: { title: ['Фрібет на {amount} {currency}', 'Не залишайте фрібет невикористаним'], text: 'Реєструйтесь і робіть першу ставку фрібетом {amount} {currency} — ризик за наш рахунок, виграш ваш.', button: 'Зробити ставку' },
            zh: { title: ['免费投注：{amount} {currency}', '别浪费您的免费注单'], text: '注册即享 {amount} {currency} 免费投注——输赢风险由我们承担。', button: '立即投注' },
            ar: { title: ['رهان مجاني: {amount} {currency}', 'لا تترك رهانك المجاني دون استخدام'], text: 'سجّل وضع أول رهان لك برهان مجاني بقيمة {amount} {currency} — المخاطرة علينا والربح لك.', button: 'راهن الآن' },
            he: { title: ['הימור חינם: {amount} {currency}', 'אל תשאיר את ההימור החינמי ללא שימוש'], text: 'הירשם ושלח את ההימור הראשון שלך עם הימור חינם של {amount} {currency} — הסיכון עלינו.', button: 'שלח הימור' },
            hi: { title: ['फ्री बेट: {amount} {currency}', 'अपना फ्री बेट यूं ही न छोड़ें'], text: 'साइन अप करें और {amount} {currency} के फ्री बेट के साथ अपना पहला दांव लगाएं — जोखिम हमारा।', button: 'बेट लगाएं' },
            id: { title: ['Taruhan gratis: {amount} {currency}', 'Jangan biarkan taruhan gratismu hangus'], text: 'Daftar dan pasang taruhan pertamamu dengan taruhan gratis {amount} {currency} — risikonya kami tanggung.', button: 'Pasang taruhan' },
            vi: { title: ['Cược miễn phí: {amount} {currency}', 'Đừng bỏ lỡ vé cược miễn phí'], text: 'Đăng ký và đặt kèo đầu tiên với cược miễn phí {amount} {currency} — rủi ro chúng tôi chịu.', button: 'Đặt cược ngay' },
            th: { title: ['เดิมพันฟรี: {amount} {currency}', 'อย่าปล่อยสิทธิ์เดิมพันฟรีทิ้งไว้'], text: 'สมัครและวางเดิมพันแรกด้วยฟรีเบต {amount} {currency} — เราออกทุนให้ ชนะรับเต็ม', button: 'วางเดิมพัน' },
            ko: { title: ['무료 베팅: {amount} {currency}', '무료 베팅 혜택을 놓치지 마세요'], text: '가입 후 {amount} {currency} 무료 베팅으로 첫 베팅을 해보세요 — 부담 없이 시작할 수 있어요.', button: '베팅하기' },
            ja: { title: ['フリーベット：{amount} {currency}', '無料ベットをお忘れなく'], text: '登録して {amount} {currency} のフリーベットで初回ベットを体験しましょう。', button: '今すぐベット' },
            ro: { title: ['Pariu gratuit: {amount} {currency}', 'Nu lăsa pariul gratuit nefolosit'], text: 'Înregistrează-te și plasează primul bilet cu un pariu gratuit de {amount} {currency} — riscul e al nostru.', button: 'Pariază acum' },
            cs: { title: ['Sázka zdarma: {amount} {currency}', 'Nenechte svou sázku zdarma propadnout'], text: 'Zaregistrujte se a vsaďte první tiket se sázkou zdarma {amount} {currency} — riziko neseme my.', button: 'Vsadit hned' },
            hu: { title: ['Ingyenes fogadás: {amount} {currency}', 'Ne hagyd veszni az ingyenes fogadásod'], text: 'Regisztrálj és tedd meg az első fogadásod {amount} {currency} ingyenes fogadással — a kockázat a miénk.', button: 'Fogadás most' },
            nl: { title: ['Gratis weddenschap: {amount} {currency}', 'Laat je gratis weddenschap niet liggen'], text: 'Meld je aan en plaats je eerste weddenschap met {amount} {currency} free bet — wij nemen het risico.', button: 'Nu wedden' },
            sv: { title: ['Gratisspel: {amount} {currency}', 'Lämna inte ditt gratisspel oanvänt'], text: 'Registrera dig och lägg ditt första spel med ett gratisspel på {amount} {currency} — vi står för insatsen.', button: 'Lägg spel' },
            el: { title: ['Δωρεάν στοίχημα: {amount} {currency}', 'Μην αφήσεις το δωρεάν στοίχημά σου'], text: 'Κάνε εγγραφή και παίξε το πρώτο σου δελτίο με δωρεάν στοίχημα {amount} {currency} — το ρίσκο είναι δικό μας.', button: 'Παίξε στοίχημα' },
            bg: { title: ['Безплатен залог: {amount} {currency}', 'Не оставяйте безплатния залог неизползван'], text: 'Регистрирайте се и направете първия си залог с {amount} {currency} фрийбет — рискът е за наша сметка.', button: 'Заложи сега' },
            kk: { title: ['{amount} {currency} фрибет', 'Фрибетіңізді босқа қалдырмаңыз'], text: 'Тіркеліп, алғашқы бәсті {amount} {currency} фрибетпен тігіңіз — тәуекел біздің мойнымызда.', button: 'Бәс тігу' },
            uz: { title: ['{amount} {currency} fribet', 'Fribetingizni ishlatmasdan qoldirmang'], text: 'Ro‘yxatdan o‘ting va birinchi garovni {amount} {currency} fribet bilan tiking — tavakkal bizdan.', button: 'Garov tikish' },
            az: { title: ['{amount} {currency} fribet', 'Fribetinizi istifadəsiz qoymayın'], text: 'Qeydiyyatdan keçin və ilk mərcinizi {amount} {currency} fribetlə edin — risk bizdən, uduş sizdən.', button: 'Mərc et' }
        },
        nutra: {
            amount: 50,
            en: { title: ["-{amount}% off your order", "Before you go: -{amount}% off"], text: "Order now and get -{amount}% off the regular price.", button: "Order with discount" },
            ru: { title: ["Скидка -{amount}% на заказ", "Перед уходом: скидка -{amount}%"], text: "Оформите заказ сейчас и получите скидку -{amount}% от обычной цены.", button: "Заказать со скидкой" },
            es: { title: ["-{amount}% en tu pedido", "Antes de irte: -{amount}% de descuento"], text: "Haz tu pedido ahora y obtén un -{amount}% sobre el precio habitual.", button: "Pedir con descuento" },
            pt: { title: ["-{amount}% no seu pedido", "Antes de sair: -{amount}% de desconto"], text: "Faça seu pedido agora e ganhe -{amount}% sobre o preço normal.", button: "Pedir com desconto" },
            fr: { title: ["-{amount}% sur votre commande", "Avant de partir : -{amount}% de remise"], text: "Commandez maintenant et profitez de -{amount}% sur le prix habituel.", button: "Commander avec remise" },
            de: { title: ["-{amount}% auf Ihre Bestellung", "Bevor Sie gehen: -{amount}% Rabatt"], text: "Bestellen Sie jetzt und erhalten Sie -{amount}% auf den regulären Preis.", button: "Mit Rabatt bestellen" },
            it: { title: ["-{amount}% sul tuo ordine", "Prima di andare: -{amount}% di sconto"], text: "Ordina ora e ottieni il -{amount}% sul prezzo normale.", button: "Ordina con sconto" },
            pl: { title: ["-{amount}% na zamówienie", "Zanim wyjdziesz: -{amount}% rabatu"], text: "Zamów teraz i otrzymaj -{amount}% od regularnej ceny.", button: "Zamów z rabatem" },
            tr: { title: ["Siparişinde %{amount} indirim", "Ayrılmadan önce: %{amount} indirim"], text: "Şimdi sipariş ver, normal fiyattan %{amount} indirim kazan.", button: "İndirimle sipariş ver" },
            uk: { title: ["Знижка -{amount}% на замовлення", "Перед тим як піти: знижка -{amount}%"], text: "Оформіть замовлення зараз і отримайте знижку -{amount}% від звичайної ціни.", button: "Замовити зі знижкою" },
            zh: { title: ["订单立减 {amount}%", "离开前：立减 {amount}%"], text: "立即下单，即享原价立减 {amount}% 优惠。", button: "立即下单" },
            ar: { title: ["خصم {amount}% على طلبك", "قبل أن تغادر: خصم {amount}%"], text: "اطلب الآن واحصل على خصم {amount}% من السعر العادي.", button: "اطلب بخصم" },
            he: { title: ["{amount}% הנחה על ההזמנה", "לפני שעוזבים: {amount}% הנחה"], text: "הזמן עכשיו וקבל {amount}% הנחה מהמחיר הרגיל.", button: "להזמנה בהנחה" },
            hi: { title: ["आपके ऑर्डर पर {amount}% की छूट", "जाने से पहले: {amount}% छूट"], text: "अभी ऑर्डर करें और नियमित कीमत पर {amount}% की छूट पाएं।", button: "छूट के साथ ऑर्डर करें" },
            id: { title: ["Diskon {amount}% untuk pesananmu", "Sebelum pergi: diskon {amount}%"], text: "Pesan sekarang dan dapatkan potongan {amount}% dari harga normal.", button: "Pesan dengan diskon" },
            vi: { title: ["Giảm {amount}% cho đơn hàng", "Trước khi rời đi: giảm {amount}%"], text: "Đặt hàng ngay hôm nay để nhận ưu đãi giảm {amount}% so với giá gốc.", button: "Đặt hàng ưu đãi" },
            th: { title: ["ลด {amount}% สำหรับออเดอร์ของคุณ", "ก่อนออกไป: ลดพิเศษ {amount}%"], text: "สั่งซื้อตอนนี้รับส่วนลด {amount}% จากราคาปกติทันที", button: "สั่งซื้อพร้อมส่วนลด" },
            ko: { title: ["주문 시 {amount}% 할인", "떠나기 전에: {amount}% 할인"], text: "지금 주문하시면 정가에서 {amount}% 할인 혜택을 받으실 수 있어요.", button: "할인가로 주문" },
            ja: { title: ["ご注文が {amount}% オフ", "離れる前に：{amount}% 割引"], text: "今すぐご注文いただくと通常価格から {amount}% オフになります。", button: "割引で注文する" },
            ro: { title: ["-{amount}% la comanda ta", "Înainte să pleci: -{amount}% reducere"], text: "Comandă acum și primești -{amount}% reducere din prețul obișnuit.", button: "Comandă cu reducere" },
            cs: { title: ["Sleva {amount}% na objednávku", "Než odejdete: sleva {amount}%"], text: "Objednejte nyní a získejte slevu {amount}% z běžné ceny.", button: "Objednat se slevou" },
            hu: { title: ["-{amount}% a rendelésedből", "Mielőtt kilépsz: -{amount}% kedvezmény"], text: "Rendelj most, és szerezz {amount}% kedvezményt a normál árból.", button: "Rendelés kedvezménnyel" },
            nl: { title: ["-{amount}% op je bestelling", "Voordat je gaat: -{amount}% korting"], text: "Bestel nu en ontvang {amount}% korting op de normale prijs.", button: "Met korting bestellen" },
            sv: { title: ["-{amount}% på din beställning", "Innan du går: -{amount}% rabatt"], text: "Beställ nu och få {amount}% rabatt på ordinarie pris.", button: "Beställ med rabatt" },
            el: { title: ["Έκπτωση -{amount}% στην παραγγελία σου", "Πριν φύγεις: έκπτωση -{amount}%"], text: "Παράγγειλε τώρα και κέρδισε -{amount}% από την κανονική τιμή.", button: "Παραγγελία με έκπτωση" },
            bg: { title: ["-{amount}% отстъпка за поръчката", "Преди да излезете: -{amount}% отстъпка"], text: "Поръчайте сега и получете -{amount}% отстъпка от редовната цена.", button: "Поръчай с отстъпка" },
            kk: { title: ["Тапсырысқа -{amount}% жеңілдік", "Кетпес бұрын: -{amount}% жеңілдік"], text: "Қазір тапсырыс беріп, әдеттегі бағадан -{amount}% жеңілдік алыңыз.", button: "Жеңілдікпен тапсырыс беру" },
            uz: { title: ["Buyurtmangizga -{amount}% chegirma", "Ketishdan oldin: -{amount}% chegirma"], text: "Hozir buyurtma bering va odatiy narxdan -{amount}% chegirma oling.", button: "Chegirma bilan buyurtma" },
            az: { title: ["Sifarişinizə -{amount}% endirim", "Çıxmazdan əvvəl: -{amount}% endirim"], text: "İndi sifariş edin və adi qiymətdən -{amount}% endirim qazanın.", button: "Endirimlə sifariş et" }
        },
        ecom: {
            amount: 40,
            en: { title: ["Save {amount}% today", "Before you go — {amount}% off"], text: "Get -{amount}% on your order. The discount applies in one tap.", button: "Apply discount" },
            ru: { title: ["Сегодня скидка {amount}%", "Перед уходом — скидка {amount}%"], text: "Получите -{amount}% на заказ. Скидка применяется в одно нажатие.", button: "Применить скидку" },
            es: { title: ["Ahorra un {amount}% hoy", "Antes de irte — {amount}% de descuento"], text: "Obtén un -{amount}% en tu pedido. El descuento se aplica con un toque.", button: "Aplicar descuento" },
            pt: { title: ["Economize {amount}% hoje", "Antes de sair — {amount}% de desconto"], text: "Ganhe -{amount}% no seu pedido. O desconto é aplicado com um toque.", button: "Aplicar desconto" },
            fr: { title: ["Économisez {amount}% aujourd’hui", "Avant de partir — {amount}% de remise"], text: "Profitez de -{amount}% sur votre commande. La remise s’applique en un geste.", button: "Appliquer la remise" },
            de: { title: ["Heute {amount}% sparen", "Bevor Sie gehen — {amount}% Rabatt"], text: "Erhalten Sie -{amount}% auf Ihre Bestellung. Der Rabatt gilt mit einem Tipp.", button: "Rabatt anwenden" },
            it: { title: ["Risparmia il {amount}% oggi", "Prima di andare — {amount}% di sconto"], text: "Ottieni il -{amount}% sul tuo ordine. Lo sconto si applica con un tocco.", button: "Applica sconto" },
            pl: { title: ["Oszczędź dziś {amount}%", "Zanim wyjdziesz — {amount}% rabatu"], text: "Otrzymaj -{amount}% na zamówienie. Rabat zastosujesz jednym dotknięciem.", button: "Zastosuj rabat" },
            tr: { title: ["Bugün %{amount} tasarruf et", "Ayrılmadan önce — %{amount} indirim"], text: "Siparişinde %{amount} indirim kazan. İndirim tek dokunuşla uygulanır.", button: "İndirimi uygula" },
            uk: { title: ["Сьогодні знижка {amount}%", "Перед тим як піти — знижка {amount}%"], text: "Отримайте -{amount}% на замовлення. Знижка застосовується одним дотиком.", button: "Застосувати знижку" },
            zh: { title: ["今天立省 {amount}%", "离开前——立减 {amount}%"], text: "订单可享 {amount}% 优惠，一键即可使用。", button: "使用优惠" },
            ar: { title: ["وفّر {amount}% اليوم", "قبل أن تغادر — خصم {amount}%"], text: "احصل على خصم {amount}% على طلبك. يُطبَّق الخصم بضغطة واحدة.", button: "تطبيق الخصم" },
            he: { title: ["חסוך {amount}% היום", "לפני שעוזבים — {amount}% הנחה"], text: "קבל {amount}% הנחה על ההזמנה. ההנחה מופעלת בלחיצה אחת.", button: "הפעל הנחה" },
            hi: { title: ["आज {amount}% बचाएं", "जाने से पहले — {amount}% छूट"], text: "अपने ऑर्डर पर {amount}% की बचत करें। छूट एक टैप में लागू होती है।", button: "डिस्काउंट लागू करें" },
            id: { title: ["Hemat {amount}% hari ini", "Sebelum pergi — diskon {amount}%"], text: "Dapatkan -{amount}% untuk pesananmu. Diskon aktif dalam satu ketukan.", button: "Pakai diskon" },
            vi: { title: ["Tiết kiệm {amount}% hôm nay", "Trước khi rời đi — giảm {amount}%"], text: "Nhận giảm {amount}% cho đơn hàng của bạn. Áp dụng chỉ với một chạm.", button: "Áp dụng ưu đãi" },
            th: { title: ["ประหยัด {amount}% วันนี้", "ก่อนออกไป — ลด {amount}%"], text: "รับส่วนลด {amount}% สำหรับคำสั่งซื้อของคุณ ใช้สิทธิ์ได้ในคลิกเดียว", button: "ใช้ส่วนลด" },
            ko: { title: ["오늘 {amount}% 절약하세요", "떠나기 전에 — {amount}% 할인"], text: "주문에 {amount}% 할인을 받으세요. 한 번의 탭으로 바로 적용됩니다.", button: "할인 적용" },
            ja: { title: ["本日 {amount}% お得", "離れる前に — {amount}% オフ"], text: "ご注文が {amount}% オフに。ワンタップで割引が適用されます。", button: "割引を適用" },
            ro: { title: ["Economisește {amount}% azi", "Înainte să pleci — {amount}% reducere"], text: "Primești -{amount}% la comanda ta. Reducerea se aplică dintr-o atingere.", button: "Aplică reducerea" },
            cs: { title: ["Ušetřete dnes {amount}%", "Než odejdete — sleva {amount}%"], text: "Získejte -{amount}% na svou objednávku. Sleva se uplatní jedním kliknutím.", button: "Uplatnit slevu" },
            hu: { title: ["Spórolj ma {amount}%-ot", "Mielőtt kilépsz — {amount}% kedvezmény"], text: "Kapj -{amount}% kedvezményt a rendelésedre egyetlen kattintással.", button: "Kedvezmény aktiválása" },
            nl: { title: ["Bespaar vandaag {amount}%", "Voordat je gaat — {amount}% korting"], text: "Krijg -{amount}% op je bestelling. De korting wordt met één tik toegepast.", button: "Korting toepassen" },
            sv: { title: ["Spara {amount}% idag", "Innan du går — {amount}% rabatt"], text: "Få -{amount}% på din beställning. Rabatten aktiveras med ett klick.", button: "Aktivera rabatt" },
            el: { title: ["Εξοικονόμησε {amount}% σήμερα", "Πριν φύγεις — έκπτωση {amount}%"], text: "Κέρδισε -{amount}% στην παραγγελία σου με ένα μόνο πάτημα.", button: "Εφαρμογή έκπτωσης" },
            bg: { title: ["Спестете {amount}% днес", "Преди да излезете — {amount}% отстъпка"], text: "Вземете -{amount}% за поръчката си. Отстъпката се прилага с едно докосване.", button: "Приложи отстъпка" },
            kk: { title: ["Бүгін {amount}% үнемдеңіз", "Кетпес бұрын — {amount}% жеңілдік"], text: "Тапсырысыңызға -{amount}% алыңыз. Жеңілдік бір басумен қолданылады.", button: "Жеңілдікті қолдану" },
            uz: { title: ["Bugun {amount}% tejang", "Ketishdan oldin — {amount}% chegirma"], text: "Buyurtmangizga -{amount}% oling. Chegirma bir bosishda qo‘llaniladi.", button: "Chegirmani qo‘llash" },
            az: { title: ["Bu gün {amount}% qənaət edin", "Çıxmazdan əvvəl — {amount}% endirim"], text: "Sifarişinizdə -{amount}% qazanın. Endirim bir toxunuşla tətbiq olunur.", button: "Endirimi tətbiq et" }
        },
        finance: {
            amount: 3000,
            money: true,
            en: { title: ["Loans up to {amount} {currency}", "Check your loan offer"], text: "See how much you can get — up to {amount} {currency}. Apply online in a few minutes, no branch visits.", button: "Check offer" },
            ru: { title: ["Займы до {amount} {currency}", "Узнайте своё предложение по займу"], text: "Узнайте, сколько можно получить — до {amount} {currency}. Заявка онлайн за несколько минут, без визитов в офис.", button: "Узнать условия" },
            es: { title: ["Préstamos de hasta {amount} {currency}", "Consulta tu oferta de préstamo"], text: "Descubre cuánto puedes obtener: hasta {amount} {currency}. Solicítalo en línea en pocos minutos, sin ir a una sucursal.", button: "Ver oferta" },
            pt: { title: ["Empréstimos de até {amount} {currency}", "Confira sua oferta de empréstimo"], text: "Veja quanto você pode receber — até {amount} {currency}. Peça online em poucos minutos, sem ir a uma agência.", button: "Ver oferta" },
            fr: { title: ["Prêts jusqu’à {amount} {currency}", "Découvrez votre offre de prêt"], text: "Découvrez combien vous pouvez obtenir — jusqu’à {amount} {currency}. Demande en ligne en quelques minutes, sans passer en agence.", button: "Voir l’offre" },
            de: { title: ["Kredite bis {amount} {currency}", "Prüfen Sie Ihr Kreditangebot"], text: "Sehen Sie, wie viel Sie bekommen können — bis zu {amount} {currency}. Online beantragen in wenigen Minuten, ohne Filialbesuch.", button: "Angebot prüfen" },
            it: { title: ["Prestiti fino a {amount} {currency}", "Scopri la tua offerta di prestito"], text: "Scopri quanto puoi ottenere — fino a {amount} {currency}. Richiesta online in pochi minuti, senza andare in filiale.", button: "Vedi l’offerta" },
            pl: { title: ["Pożyczki do {amount} {currency}", "Sprawdź swoją ofertę pożyczki"], text: "Sprawdź, ile możesz otrzymać — do {amount} {currency}. Wniosek online w kilka minut, bez wizyty w oddziale.", button: "Sprawdź ofertę" },
            tr: { title: ["{amount} {currency} kadar kredi", "Kredi teklifini kontrol et"], text: "Ne kadar alabileceğini gör — {amount} {currency} kadar. Şubeye gitmeden, birkaç dakikada online başvur.", button: "Teklifi gör" },
            uk: { title: ["Позики до {amount} {currency}", "Дізнайтеся свою пропозицію щодо позики"], text: "Дізнайтеся, скільки можна отримати — до {amount} {currency}. Заявка онлайн за кілька хвилин, без візитів до офісу.", button: "Дізнатися умови" },
            zh: { title: ["最高 {amount} {currency} 贷款", "查看您的贷款方案"], text: "看看您最多能贷多少——最高 {amount} {currency}。几分钟在线申请，无需前往网点。", button: "查看方案" },
            ar: { title: ["تمويل حتى {amount} {currency}", "تحقّق من عرض التمويل الخاص بك"], text: "اعرف كم يمكنك الحصول عليه — حتى {amount} {currency}. قدّم عبر الإنترنت خلال دقائق دون زيارة الفرع.", button: "عرض التفاصيل" },
            he: { title: ["הלוואות עד {amount} {currency}", "בדוק את הצעת ההלוואה שלך"], text: "גלה כמה תוכל לקבל — עד {amount} {currency}. בקשה אונליין תוך דקות, ללא הגעה לסניף.", button: "לבדיקת ההצעה" },
            hi: { title: ["{amount} {currency} तक का लोन", "अपना लोन ऑफर जांचें"], text: "जानें आपको कितना मिल सकता है — {amount} {currency} तक। कुछ ही मिनटों में ऑनलाइन आवेदन करें।", button: "ऑफर देखें" },
            id: { title: ["Pinjaman hingga {amount} {currency}", "Cek penawaran pinjamanmu"], text: "Lihat berapa yang bisa kamu dapatkan — hingga {amount} {currency}. Ajukan online dalam beberapa menit.", button: "Cek penawaran" },
            vi: { title: ["Khoản vay đến {amount} {currency}", "Kiểm tra hạn mức vay của bạn"], text: "Xem bạn có thể nhận tối đa {amount} {currency}. Đăng ký trực tuyến chỉ vài phút, không cần đến quầy.", button: "Xem điều kiện" },
            th: { title: ["สินเชื่อสูงสุด {amount} {currency}", "ตรวจสอบข้อเสนอสินเชื่อของคุณ"], text: "ดูวงเงินที่คุณสามารถรับได้สูงสุด {amount} {currency} สมัครออนไลน์ได้ในไม่กี่นาที", button: "ดูข้อเสนอ" },
            ko: { title: ["최대 {amount} {currency} 대출", "맞춤 대출 조건 확인하기"], text: "최대 {amount} {currency}까지 가능 한도를 확인하세요. 지점 방문 없이 몇 분 만에 온라인 신청.", button: "조건 확인" },
            ja: { title: ["最大 {amount} {currency} の融資", "ローン条件をチェック"], text: "最大 {amount} {currency} までご利用可能。来店不要で数分でオンライン申込できます。", button: "条件を見る" },
            ro: { title: ["Împrumuturi până la {amount} {currency}", "Verifică oferta ta de credit"], text: "Vezi cât poți obține — până la {amount} {currency}. Aplici online în câteva minute, fără drumuri la sucursală.", button: "Vezi oferta" },
            cs: { title: ["Půjčky až do {amount} {currency}", "Zkontrolujte svou nabídku půjčky"], text: "Zjistěte, kolik můžete získat — až {amount} {currency}. Žádost online za pár minut, bez návštěvy pobočky.", button: "Zobrazit nabídku" },
            hu: { title: ["Hitel akár {amount} {currency}-ig", "Nézd meg a hitelajánlatod"], text: "Nézd meg, mennyit kaphatsz — akár {amount} {currency}. Online igénylés pár perc alatt, fióklátogatás nélkül.", button: "Ajánlat megtekintése" },
            nl: { title: ["Leningen tot {amount} {currency}", "Bekijk je leenaanbod"], text: "Zie hoeveel je kunt krijgen — tot {amount} {currency}. Vraag in enkele minuten online aan.", button: "Bekijk aanbod" },
            sv: { title: ["Lån upp till {amount} {currency}", "Kolla ditt låneerbjudande"], text: "Se hur mycket du kan få — upp till {amount} {currency}. Ansök online på några minuter utan kontorsbesök.", button: "Se erbjudande" },
            el: { title: ["Δάνεια έως {amount} {currency}", "Δες την προσφορά δανείου σου"], text: "Δες πόσα μπορείς να πάρεις — έως {amount} {currency}. Αίτηση online σε λίγα λεπτά, χωρίς επίσκεψη σε κατάστημα.", button: "Δες την προσφορά" },
            bg: { title: ["Кредити до {amount} {currency}", "Проверете вашата оферта за кредит"], text: "Вижте колко можете да получите — до {amount} {currency}. Онлайн заявка за минути, без посещение на офис.", button: "Виж условията" },
            kk: { title: ["{amount} {currency} дейін қарыз", "Қарыз ұсынысын тексеріңіз"], text: "{amount} {currency} дейін қанша ала алатыныңызды біліңіз. Бірнеше минутта онлайн өтінім.", button: "Шарттарды көру" },
            uz: { title: ["{amount} {currency} gacha qarz", "Qarz taklifingizni tekshiring"], text: "{amount} {currency} gacha qancha olishingiz mumkinligini ko‘ring. Ofisga bormasdan bir necha daqiqada onlayn ariza.", button: "Shartlarni ko‘rish" },
            az: { title: ["{amount} {currency}-dək kredit", "Kredit təklifinizi yoxlayın"], text: "{amount} {currency}-dək nə qədər ala biləcəyinizi görün. Filiala getmədən bir neçə dəqiqəyə onlayn müraciət edin.", button: "Təklifə bax" }
        },
        crypto: {
            amount: 100,
            en: { title: ['+{amount}% on your first deposit', 'Your crypto bonus is active'], text: 'Deposit today and get a +{amount}% bonus credited instantly. Trade the top coins from day one.', button: 'Start trading' },
            ru: { title: ['+{amount}% к первому депозиту', 'Ваш крипто-бонус активен'], text: 'Пополните счёт сегодня — бонус +{amount}% зачислится мгновенно. Торгуйте топовыми монетами с первого дня.', button: 'Начать торговлю' },
            es: { title: ['+{amount}% en tu primer depósito', 'Tu bono cripto está activo'], text: 'Deposita hoy y recibe un bono del +{amount}% acreditado al instante. Opera con las principales monedas desde el primer día.', button: 'Empezar a operar' },
            pt: { title: ['+{amount}% no primeiro depósito', 'Seu bônus cripto está ativo'], text: 'Deposite hoje e receba +{amount}% creditados na hora. Opere as principais moedas desde o primeiro dia.', button: 'Começar a operar' },
            fr: { title: ['+{amount}% sur votre premier dépôt', 'Votre bonus crypto est actif'], text: 'Déposez aujourd\u2019hui et recevez un bonus de +{amount}% crédité instantanément. Tradez les principales cryptos dès le premier jour.', button: 'Commencer' },
            de: { title: ['+{amount}% auf Ihre erste Einzahlung', 'Ihr Krypto-Bonus ist aktiv'], text: 'Zahlen Sie heute ein und erhalten Sie +{amount}% sofort gutgeschrieben. Handeln Sie die Top-Coins ab Tag eins.', button: 'Jetzt starten' },
            it: { title: ['+{amount}% sul primo deposito', 'Il tuo bonus crypto è attivo'], text: 'Deposita oggi e ricevi un bonus +{amount}% accreditato all\u2019istante. Scambia le top crypto dal primo giorno.', button: 'Inizia ora' },
            pl: { title: ['+{amount}% do pierwszego depozytu', 'Twój bonus krypto jest aktywny'], text: 'Zdeponuj dziś i otrzymaj bonus +{amount}% zaliczony od razu. Handluj topowymi kryptowalutami od pierwszego dnia.', button: 'Zacznij handlować' },
            tr: { title: ['İlk yatırımına +%{amount}', 'Kripto bonusun aktif'], text: 'Bugün yatır, +%{amount} bonus anında hesabına geçsin. İlk günden en iyi coinlerle işlem yap.', button: 'İşleme başla' },
            uk: { title: ['+{amount}% до першого депозиту', 'Ваш крипто-бонус активний'], text: 'Поповніть рахунок сьогодні — бонус +{amount}% зарахується миттєво. Торгуйте топовими монетами з першого дня.', button: 'Почати торгівлю' },
            zh: { title: ['首存加赠 {amount}%', '您的加密奖励已激活'], text: '今日充值即享 +{amount}% 奖励，实时到账，第一天起交易主流币。', button: '开始交易' },
            ar: { title: ['+{amount}% على أول إيداع لك', 'مكافأة الكريبتو الخاصة بك مفعّلة'], text: 'أودع اليوم واحصل على مكافأة +{amount}% تُضاف فوراً. تداول أبرز العملات من اليوم الأول.', button: 'ابدأ التداول' },
            he: { title: ['+{amount}% על ההפקדה הראשונה', 'בונוס הקריפטו שלך פעיל'], text: 'הפקד היום וקבל בונוס +{amount}% ישירות לחשבון. סחור במטבעות המובילים מהיום הראשון.', button: 'התחל לסחור' },
            hi: { title: ['पहले डिपॉज़िट पर +{amount}%', 'आपका क्रिप्टो बोनस सक्रिय है'], text: 'आज डिपॉज़िट करें और +{amount}% बोनस तुरंत पाएं। पहले दिन से टॉप कॉइन्स में ट्रेड करें।', button: 'ट्रेडिंग शुरू करें' },
            id: { title: ['+{amount}% untuk deposit pertama', 'Bonus kriptomu sudah aktif'], text: 'Deposit hari ini dan dapatkan bonus +{amount}% langsung masuk. Trading koin teratas mulai hari pertama.', button: 'Mulai trading' },
            vi: { title: ['+{amount}% cho lần nạp đầu tiên', 'Thưởng crypto của bạn đã kích hoạt'], text: 'Nạp tiền hôm nay để nhận thưởng +{amount}% cộng ngay lập tức. Giao dịch các đồng coin hàng đầu ngay từ ngày đầu.', button: 'Bắt đầu giao dịch' },
            th: { title: ['รับเพิ่ม +{amount}% สำหรับการฝากครั้งแรก', 'โบนัสคริปโตของคุณพร้อมใช้งานแล้ว'], text: 'ฝากเงินวันนี้รับโบนัส +{amount}% ทันที เทรดเหรียญยอดนิยมได้ตั้งแต่วันแรก', button: 'เริ่มเทรด' },
            ko: { title: ['첫 입금 시 +{amount}% 보너스', '크립토 보너스가 활성화되었어요'], text: '오늘 입금하면 +{amount}% 보너스가 즉시 지급됩니다. 첫날부터 주요 코인을 거래해 보세요.', button: '거래 시작' },
            ja: { title: ['初回入金に +{amount}% ボーナス', '暗号資産ボーナスが有効です'], text: '本日ご入金いただくと +{amount}% ボーナスを即時付与。初日から主要銘柄を取引できます。', button: '取引を始める' },
            ro: { title: ['+{amount}% la prima depunere', 'Bonusul tău crypto este activ'], text: 'Depune azi și primești bonus +{amount}% creditat instant. Tranzacționează cele mai populare monede din prima zi.', button: 'Începe să tranzacționezi' },
            cs: { title: ['+{amount}% k prvnímu vkladu', 'Váš krypto bonus je aktivní'], text: 'Vložte dnes a získejte bonus +{amount}% připsaný okamžitě. Obchodujte hlavní kryptoměny od prvního dne.', button: 'Začít obchodovat' },
            hu: { title: ['+{amount}% az első befizetésre', 'A kriptobónuszod aktív'], text: 'Fizess be ma, és a +{amount}% bónusz azonnal jóváírásra kerül. Kereskedj a top coinokkal az első naptól.', button: 'Kereskedés indítása' },
            nl: { title: ['+{amount}% op je eerste storting', 'Je cryptobonus is actief'], text: 'Stort vandaag en ontvang direct +{amount}% bonus. Handel vanaf dag één in de topmunten.', button: 'Start met handelen' },
            sv: { title: ['+{amount}% på din första insättning', 'Din kryptobonus är aktiv'], text: 'Sätt in idag och få +{amount}% i bonus direkt. Handla de största kryptovalutorna från dag ett.', button: 'Börja handla' },
            el: { title: ['+{amount}% στην πρώτη κατάθεση', 'Το crypto μπόνους σου είναι ενεργό'], text: 'Κατάθεσε σήμερα και πάρε μπόνους +{amount}% άμεσα. Κάνε συναλλαγές στα κορυφαία νομίσματα από την πρώτη μέρα.', button: 'Ξεκίνα συναλλαγές' },
            bg: { title: ['+{amount}% към първия депозит', 'Вашият крипто бонус е активен'], text: 'Депозирайте днес и получете +{amount}% бонус веднага. Търгувайте топ монети от първия ден.', button: 'Започни търговия' },
            kk: { title: ['Алғашқы депозитке +{amount}%', 'Крипто-бонусыңыз белсенді'], text: 'Бүгін шотты толтырыңыз — +{amount}% бонус бірден түседі. Бірінші күннен топ монеталармен сауда жасаңыз.', button: 'Сауданы бастау' },
            uz: { title: ['Birinchi depozitga +{amount}%', 'Kripto bonusingiz faol'], text: 'Bugun hisobni to‘ldiring — +{amount}% bonus darhol qo‘shiladi. Birinchi kundanoq top koinlar bilan savdo qiling.', button: 'Savdoni boshlash' },
            az: { title: ['İlk depozitə +{amount}%', 'Kripto bonusunuz aktivdir'], text: 'Bu gün depozit edin — +{amount}% bonus dərhal hesabınıza köçsün. İlk gündən top koinlərlə ticarət edin.', button: 'Ticarətə başla' }
        }
    };

    // Default illustrations — compact inline SVG, no requests, nothing to
    // upload. The operator can override any of them from the media library.
    var ART = {
        neutral: "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 96 96'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%236366f1'/%3E%3Cstop offset='1' stop-color='%238b5cf6'/%3E%3C/linearGradient%3E%3C/defs%3E%3Crect x='18' y='40' width='60' height='42' rx='6' fill='url(%23g)'/%3E%3Crect x='14' y='32' width='68' height='14' rx='4' fill='%234f46e5'/%3E%3Crect x='43' y='32' width='10' height='50' fill='%23c7d2fe'/%3E%3Cpath d='M48 32c-12-2-20-8-18-15 2-6 12-5 18 8 6-13 16-14 18-8 2 7-6 13-18 15z' fill='%23f43f5e'/%3E%3C/svg%3E",
        gambling: "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 96 96'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%23f59e0b'/%3E%3Cstop offset='1' stop-color='%23d97706'/%3E%3C/linearGradient%3E%3C/defs%3E%3Ccircle cx='48' cy='48' r='30' fill='url(%23g)'/%3E%3Ccircle cx='48' cy='48' r='21' fill='%23fffbeb'/%3E%3Crect x='44' y='32' width='8' height='32' rx='2' fill='%237c2d12'/%3E%3Crect x='32' y='44' width='32' height='8' rx='2' fill='%237c2d12'/%3E%3Ccircle cx='48' cy='30' r='7' fill='%23f43f5e'/%3E%3Ccircle cx='30' cy='48' r='7' fill='%2316a34a'/%3E%3Ccircle cx='66' cy='48' r='7' fill='%2316a34a'/%3E%3Ccircle cx='48' cy='66' r='7' fill='%23f43f5e'/%3E%3C/svg%3E",
        betting: "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 96 96'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%2322c55e'/%3E%3Cstop offset='1' stop-color='%2316a34a'/%3E%3C/linearGradient%3E%3C/defs%3E%3Ccircle cx='48' cy='50' r='30' fill='url(%23g)'/%3E%3Cpath d='M48 28l12 9-5 13H41l-5-13z' fill='%23fff'/%3E%3Cpath d='M48 72l-11-8 4-12h14l4 12z' fill='%23f8fafc'/%3E%3Cpath d='M36 49l4-12M60 49l-4-12M44 60l-4 12M52 60l4 12' stroke='%2316572f' stroke-width='2' fill='none'/%3E%3C/svg%3E",
        nutra: "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 96 96'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%2334d399'/%3E%3Cstop offset='1' stop-color='%23059669'/%3E%3C/linearGradient%3E%3C/defs%3E%3Cpath d='M30 20h36v56a10 10 0 01-10 10H40a10 10 0 01-10-10z' fill='url(%23g)'/%3E%3Cpath d='M30 20h36v14a18 14 0 01-36 0z' fill='%23fff' opacity='.85'/%3E%3Crect x='40' y='44' width='16' height='42' rx='8' fill='%23fff' opacity='.9' transform='rotate(28 48 65)'/%3E%3C/svg%3E",
        ecom: "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 96 96'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%2338bdf8'/%3E%3Cstop offset='1' stop-color='%230284c7'/%3E%3C/linearGradient%3E%3C/defs%3E%3Cpath d='M26 34h44l-4 44a8 8 0 01-8 7H38a8 8 0 01-8-7z' fill='url(%23g)'/%3E%3Cpath d='M34 34v-6a14 14 0 0128 0v6' fill='none' stroke='%23036591' stroke-width='6' stroke-linecap='round'/%3E%3Ccircle cx='66' cy='26' r='14' fill='%23f43f5e'/%3E%3Ctext x='66' y='32' font-family='Arial,sans-serif' font-size='16' font-weight='700' fill='%23fff' text-anchor='middle'%3E-%3C/text%3E%3C/svg%3E",
        finance: "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 96 96'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%23fbbf24'/%3E%3Cstop offset='1' stop-color='%23b45309'/%3E%3C/linearGradient%3E%3C/defs%3E%3Cellipse cx='48' cy='30' rx='26' ry='10' fill='%23fde68a'/%3E%3Cpath d='M22 30v14c0 6 12 10 26 10s26-4 26-10V30' fill='url(%23g)'/%3E%3Cellipse cx='48' cy='48' rx='26' ry='10' fill='%23fde68a' opacity='.9'/%3E%3Cpath d='M22 48v14c0 6 12 10 26 10s26-4 26-10V48' fill='url(%23g)'/%3E%3Cellipse cx='48' cy='66' rx='26' ry='10' fill='%23fde68a' opacity='.8'/%3E%3C/svg%3E",
        crypto: "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 96 96'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%23f7931a'/%3E%3Cstop offset='1' stop-color='%23c2410c'/%3E%3C/linearGradient%3E%3C/defs%3E%3Ccircle cx='48' cy='48' r='32' fill='url(%23g)'/%3E%3Ccircle cx='48' cy='48' r='24' fill='%23fff7ed'/%3E%3Ctext x='48' y='62' font-family='Arial,sans-serif' font-size='34' font-weight='700' fill='%23c2410c' text-anchor='middle'%3E%E2%82%BF%3C/text%3E%3C/svg%3E"
    };

    // Accent color per design, used when the operator has not set one.
    var DESIGN_ACCENT = { card: '#4f46e5', gift: '#e11d48', alert: '#ea580c' };

    // === Bootstrap ==========================================================
    function config() {
        var el = document.querySelector('script[data-orbitra-popup]');
        if (!el) { return null; }
        try { return JSON.parse(el.getAttribute('data-orbitra-popup') || ''); }
        catch (e) { return null; }
    }

    function beacon(url) {
        try { if (navigator.sendBeacon && navigator.sendBeacon(url)) { return; } } catch (e) {}
        try { if (window.fetch) { fetch(url, { keepalive: true, mode: 'no-cors' }).catch(function () {}); return; } } catch (e) {}
        try { new Image().src = url; } catch (e) {}
    }

    function storeGet(key) {
        try { return window.localStorage.getItem(key); } catch (e) {}
        var m = document.cookie.match(new RegExp('(?:^|;\\s*)' + key + '=([^;]*)'));
        return m ? m[1] : null;
    }

    function storeSet(key, value, maxAgeSeconds) {
        try { window.localStorage.setItem(key, value); } catch (e) {}
        try {
            document.cookie = key + '=' + value + '; path=/; max-age=' + maxAgeSeconds
                + (location.protocol === 'https:' ? '; Secure' : '') + '; SameSite=Lax';
        } catch (e) {}
    }

    // Once per visitor per N hours (localStorage + cookie). 0 = every page.
    function frequencyOk(cfg) {
        if (!cfg.frequencyHours) { return true; }
        var seen = parseInt(storeGet('orbitra_pp') || '0', 10) || 0;
        return (Date.now() - seen) >= cfg.frequencyHours * 3600 * 1000;
    }

    // Locks background page scrolling while the popup is visible, including
    // iOS Safari where overflow:hidden alone does not stop touch scrolling.
    // Restores only the exact inline properties we touched.
    function lockPageScroll() {
        var root = document.documentElement;
        var body = document.body;
        if (!root || !body) { return function () {}; }
        var x = window.scrollX || window.pageXOffset || 0;
        var y = window.scrollY || window.pageYOffset || 0;
        var saved = [];
        function setProp(el, prop, val) {
            saved.push([el, prop, el.style.getPropertyValue(prop), el.style.getPropertyPriority(prop)]);
            el.style.setProperty(prop, val, 'important');
        }
        var gutter = Math.max(0, (window.innerWidth || 0) - (root.clientWidth || 0));
        var padRight = 0;
        try { padRight = parseFloat(window.getComputedStyle(body).paddingRight) || 0; } catch (e) {}
        setProp(root, 'scroll-behavior', 'auto');
        setProp(root, 'overflow', 'hidden');
        setProp(root, 'overscroll-behavior', 'none');
        setProp(body, 'position', 'fixed');
        setProp(body, 'top', (-y) + 'px');
        setProp(body, 'left', (-x) + 'px');
        setProp(body, 'width', '100%');
        setProp(body, 'overflow', 'hidden');
        if (gutter > 0) { setProp(body, 'padding-right', (padRight + gutter) + 'px'); }

        var released = false;
        return function () {
            if (released) { return; }
            released = true;
            for (var i = saved.length - 1; i >= 1; i--) {
                var s = saved[i];
                if (s[2]) { s[0].style.setProperty(s[1], s[2], s[3]); }
                else { s[0].style.removeProperty(s[1]); }
            }
            try { window.scrollTo(x, y); } catch (e) {}
            if (saved[0]) {
                var s0 = saved[0];
                if (s0[2]) { s0[0].style.setProperty(s0[1], s0[2], s0[3]); }
                else { s0[0].style.removeProperty(s0[1]); }
            }
        };
    }

    // Never interrupt a visitor actively typing in a landing form.
    function isTypingInForm() {
        var el = document.activeElement;
        if (!el || el === document.body || el === document.documentElement) { return false; }
        var tag = (el.tagName || '').toUpperCase();
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') { return true; }
        if (el.isContentEditable) { return true; }
        try {
            if (el.closest && el.closest('input,textarea,select,[contenteditable="true"]')) { return true; }
        } catch (e) {}
        return false;
    }

    // === Language & copy ====================================================
    function resolveLanguage(cfg, pack) {
        var allowed = null;
        if (cfg.languages) {
            allowed = {};
            String(cfg.languages).split(',').forEach(function (l) {
                var k = String(l).trim().toLowerCase().replace(/_/g, '-');
                if (k) { allowed[k] = true; }
            });
        }
        function pick(code) {
            if (!code) { return null; }
            code = String(code).toLowerCase().replace(/_/g, '-')
                .replace(/^iw(?=-|$)/, 'he')
                .replace(/^in(?=-|$)/, 'id')
                .replace(/^no(?=-|$)/, 'nb');
            if (pack[code]) { return (!allowed || allowed[code]) ? code : null; }
            var base = code.split('-')[0];
            if (pack[base] && (!allowed || allowed[base] || allowed[code])) { return base; }
            return null;
        }
        if (cfg.langMode === 'forced') {
            var forced = pick(cfg.lang);
            if (forced) { return forced; }
        } else {
            var nav = navigator.languages || [navigator.language || ''];
            for (var i = 0; i < nav.length; i++) {
                var hit = pick(nav[i]);
                if (hit) { return hit; }
            }
        }
        return 'en';
    }

    function countryName(iso, lang) {
        try {
            if (window.Intl && Intl.DisplayNames) {
                var dn = new Intl.DisplayNames([lang], { type: 'region' });
                var name = dn.of(iso);
                if (name && name !== iso) { return name; }
            }
        } catch (e) {}
        return iso;
    }

    // Rounds a converted amount to a figure a person would print on a banner:
    // two significant digits snapped to 1 / 1.5 / 2 / 2.5 / 3 / 4 / 5 / 7.5.
    // 250 USD -> 220 EUR -> 200 €; 250 USD -> 6.5M VND -> 7 500 000 ₫.
    function niceAmount(x) {
        if (!(x > 0)) { return x; }
        var p = Math.pow(10, Math.floor(Math.log(x) / Math.LN10));
        var steps = [1, 1.5, 2, 2.5, 3, 4, 5, 7.5, 10];
        var best = steps[0], diff = Infinity;
        for (var i = 0; i < steps.length; i++) {
            var d = Math.abs(x / p - steps[i]);
            if (d < diff) { diff = d; best = steps[i]; }
        }
        return Math.round(best * p);
    }

    function buildCopy(cfg) {
        var vertical = TEXTS[cfg.vertical] ? cfg.vertical : 'neutral';
        var pack = TEXTS[vertical];
        var lang = resolveLanguage(cfg, pack);
        var set = pack[lang] || pack.en;

        var amount = cfg.amount !== undefined && cfg.amount !== null && String(cfg.amount) !== ''
            ? cfg.amount : pack.amount;
        var amountNum = Number(amount);
        if (pack.money && isFinite(amountNum) && cfg.geo && Number(cfg.geo.rate) > 0) {
            amountNum = niceAmount(amountNum * Number(cfg.geo.rate));
        }
        var amountStr = isFinite(amountNum)
            ? amountNum.toLocaleString(lang === 'en' ? 'en-US' : lang)
            : String(amount);

        var vars = {
            amount: amountStr,
            currency: (cfg.geo && cfg.geo.currency) || '$',
            country: countryName((cfg.geo && cfg.geo.country) || '', lang)
        };
        function subst(s) {
            return String(s).replace(/\{(amount|currency|country)\}/g, function (_, k) {
                return vars[k];
            });
        }

        var titleIdx = Math.floor(Math.random() * set.title.length);
        var copy = {
            title: subst(set.title[titleIdx]),
            text: subst(set.text),
            button: subst(set.button),
            lang: lang
        };
        // Operator overrides from settings win over the dictionary.
        if (cfg.customTexts) {
            if (cfg.customTexts.title) { copy.title = subst(cfg.customTexts.title); titleIdx = 0; }
            if (cfg.customTexts.text) { copy.text = subst(cfg.customTexts.text); }
            if (cfg.customTexts.button) { copy.button = subst(cfg.customTexts.button); }
        }
        copy.titleIdx = titleIdx;
        copy.art = cfg.image || ART[vertical] || ART.neutral;
        return copy;
    }

    // === Rendering ==========================================================
    // Three genuinely distinct visual designs:
    //   card  — clean bright card with generous photo & soft shadow
    //   gift  — dark midnight/VIP showcase card with accent glow
    //   alert — high-contrast banner header bar in the accent color
    var CSS = ''
        + ':host{all:initial}'
        + '*,*::before,*::after{box-sizing:border-box}'
        + '.opp-root{position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(15,23,42,.6);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;-webkit-font-smoothing:antialiased}'
        + '.opp-root.opp-pos-bottom{align-items:flex-end;padding:0}'
        + '.opp-card{position:relative;width:100%;max-width:380px;background:#fff;border-radius:20px;padding:24px 22px 22px;text-align:center;box-shadow:0 24px 64px rgba(2,6,23,.38);color:#0f172a;overflow:hidden}'
        + '.opp-pos-bottom .opp-card{max-width:520px;border-radius:24px 24px 0 0;padding-bottom:calc(22px + env(safe-area-inset-bottom,0px))}'
        + '.opp-close{position:absolute;z-index:2;top:10px;right:10px;width:30px;height:30px;padding:0;border:0;border-radius:50%;background:rgba(255,255,255,.92);color:#64748b;font-size:20px;line-height:30px;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;transition:background .15s ease,color .15s ease}'
        + '.opp-root[dir="rtl"] .opp-close{right:auto;left:10px}'
        + '.opp-close:hover{background:#f1f5f9;color:#0f172a}'
        + '.opp-img{display:block;width:88px;height:88px;margin:0 auto 14px;-webkit-user-drag:none;user-select:none}'
        + '.opp-img.opp-photo{width:100%;height:172px;object-fit:cover;border-radius:14px;margin:0 0 16px;background:#f1f5f9}'
        + '.opp-pos-bottom .opp-img.opp-photo{height:150px}'
        + '.opp-title{margin:0 0 8px;font-size:20px;line-height:1.25;font-weight:800;letter-spacing:-.01em;overflow-wrap:anywhere}'
        + '.opp-text{margin:0 0 18px;font-size:14.5px;line-height:1.5;color:#475569;overflow-wrap:anywhere}'
        + '.opp-btn{display:block;width:100%;padding:14px 16px;border:0;border-radius:12px;background:linear-gradient(135deg,var(--opp-accent),var(--opp-accent-2));color:#fff;font-size:16px;font-weight:700;text-decoration:none;cursor:pointer;box-shadow:0 10px 24px -8px var(--opp-accent);transition:transform .12s ease,box-shadow .12s ease;overflow-wrap:anywhere}'
        + '.opp-btn:hover{transform:translateY(-1px);box-shadow:0 14px 28px -8px var(--opp-accent)}'
        /* Design: gift (dark VIP showcase) */
        + '.opp-design-gift .opp-card{background:linear-gradient(160deg,#0f172a 0%,#1e1b4b 100%);color:#f8fafc;border:1px solid rgba(255,255,255,.14);box-shadow:0 28px 70px rgba(2,6,23,.65)}'
        + '.opp-design-gift .opp-card::before{content:"";position:absolute;inset:0 0 auto 0;height:4px;background:linear-gradient(90deg,var(--opp-accent),var(--opp-accent-2))}'
        + '.opp-design-gift .opp-close{background:rgba(255,255,255,.12);color:#cbd5e1}'
        + '.opp-design-gift .opp-close:hover{background:rgba(255,255,255,.22);color:#fff}'
        + '.opp-design-gift .opp-img.opp-photo{background:#1e293b;border:1px solid rgba(255,255,255,.1)}'
        + '.opp-design-gift .opp-text{color:#cbd5e1}'
        + '.opp-design-gift .opp-btn{box-shadow:0 12px 30px -6px var(--opp-accent)}'
        /* Design: alert (accent header bar) */
        + '.opp-design-alert .opp-card{padding:0;border:2px solid var(--opp-accent);border-radius:16px}'
        + '.opp-design-alert .opp-alert-bar{background:linear-gradient(135deg,var(--opp-accent),var(--opp-accent-2));color:#fff;padding:16px 46px 14px 20px;text-align:left}'
        + '.opp-root[dir="rtl"].opp-design-alert .opp-alert-bar{padding:16px 20px 14px 46px;text-align:right}'
        + '.opp-design-alert .opp-alert-bar .opp-title{margin:0;font-size:17px;color:#fff}'
        + '.opp-design-alert .opp-close{top:11px;right:11px;background:rgba(255,255,255,.2);color:#fff}'
        + '.opp-root[dir="rtl"].opp-design-alert .opp-close{right:auto;left:11px}'
        + '.opp-design-alert .opp-close:hover{background:rgba(255,255,255,.35);color:#fff}'
        + '.opp-design-alert .opp-body{padding:18px 20px 20px}'
        + '.opp-pos-bottom.opp-design-alert .opp-body{padding-bottom:calc(20px + env(safe-area-inset-bottom,0px))}'
        /* Animations */
        + '.opp-root.opp-anim-fade .opp-card{animation:opp-fade .25s ease both}'
        + '.opp-root.opp-anim-zoom .opp-card{animation:opp-zoom .28s cubic-bezier(.2,.9,.3,1.2) both}'
        + '.opp-root.opp-anim-slide .opp-card{animation:opp-slide .3s cubic-bezier(.2,.9,.3,1.1) both}'
        + '@keyframes opp-fade{from{opacity:0}to{opacity:1}}'
        + '@keyframes opp-zoom{from{opacity:0;transform:scale(.92)}to{opacity:1;transform:scale(1)}}'
        + '@keyframes opp-slide{from{opacity:0;transform:translateY(34px)}to{opacity:1;transform:translateY(0)}}'
        + '@media (prefers-reduced-motion:reduce){.opp-card{animation:none!important;transition:none!important}}';

    function darken(hex, fallback) {
        if (!/^#[0-9a-f]{6}$/i.test(String(hex || ''))) { return fallback; }
        var n = parseInt(hex.slice(1), 16);
        var r = Math.max(0, (n >> 16) - 28), g = Math.max(0, ((n >> 8) & 255) - 28), b = Math.max(0, (n & 255) - 28);
        return '#' + ((r << 16) | (g << 8) | b).toString(16).padStart(6, '0');
    }

    function offerUrl(cfg) {
        var url = String(cfg.offer || '');
        if (!url) { return url; }
        // Current page GET params ride along (the tracker's /?_lp=1 handler
        // merges only its whitelisted keys, so nothing hostile gets through).
        var search = window.location.search.replace(/^\?/, '');
        if (search) { url += (url.indexOf('?') === -1 ? '?' : '&') + search; }
        // Mark the click for the network side too; sub_id_30 is the slot
        // least likely to be used by a landing's own choice widgets.
        url += (url.indexOf('?') === -1 ? '?' : '&') + 'sub_id_30=popup';
        return url;
    }

    function show(cfg) {
        var existing = document.getElementById('opp-root');
        if (existing) { existing.parentNode && existing.parentNode.removeChild(existing); }

        var copy = buildCopy(cfg);
        var design = cfg.designs && cfg.designs.length
            ? cfg.designs[Math.floor(Math.random() * cfg.designs.length)]
            : 'card';
        var accent = cfg.accent || DESIGN_ACCENT[design] || DESIGN_ACCENT.card;
        var variant = design + '.' + copy.titleIdx;
        var isRtl = /^(ar|he|fa|ur)(-|$)/i.test(copy.lang || '');

        var host = document.createElement('div');
        host.id = 'opp-root';
        host.lang = copy.lang;
        host.dir = isRtl ? 'rtl' : 'ltr';

        // Isolate popup markup and styles inside a Shadow DOM so landing CSS
        // cannot break layout; fall back to light DOM if unsupported.
        var container = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;
        var style = document.createElement('style');
        style.textContent = CSS;
        container.appendChild(style);

        var root = document.createElement('div');
        root.className = 'opp-root opp-anim-' + (cfg.animation || 'zoom')
            + (cfg.position === 'bottom' ? ' opp-pos-bottom' : '')
            + (' opp-design-' + design);
        root.dir = isRtl ? 'rtl' : 'ltr';
        root.style.setProperty('--opp-accent', accent);
        root.style.setProperty('--opp-accent-2', darken(accent, accent));

        var href = offerUrl(cfg);
        var imgClass = 'opp-img' + (/^data:/.test(copy.art) ? '' : ' opp-photo');
        var imgTag = '<img class="' + imgClass + '" alt="" src="' + copy.art.replace(/"/g, '&quot;') + '">';
        var btnTag = href ? '<a class="opp-btn" href="' + href.replace(/"/g, '&quot;') + '" rel="noopener"></a>' : '';

        if (design === 'alert') {
            root.innerHTML =
                '<div class="opp-card" role="dialog" aria-modal="true">'
                + '<button type="button" class="opp-close" aria-label="Close">&times;</button>'
                + '<div class="opp-alert-bar"><h3 class="opp-title"></h3></div>'
                + '<div class="opp-body">'
                + imgTag
                + '<p class="opp-text"></p>'
                + btnTag
                + '</div>'
                + '</div>';
        } else {
            root.innerHTML =
                '<div class="opp-card" role="dialog" aria-modal="true">'
                + '<button type="button" class="opp-close" aria-label="Close">&times;</button>'
                + imgTag
                + '<h3 class="opp-title"></h3>'
                + '<p class="opp-text"></p>'
                + btnTag
                + '</div>';
        }
        // textContent, not innerHTML interpolation: the copy may carry quotes
        // and angle brackets from operator custom texts.
        root.querySelector('.opp-title').textContent = copy.title;
        root.querySelector('.opp-text').textContent = copy.text;
        var btn = root.querySelector('.opp-btn');
        if (btn) { btn.textContent = copy.button; }
        container.appendChild(root);

        var previousFocus = document.activeElement;
        var unlockScroll = lockPageScroll();

        function report(event) {
            var q = cfg.endpoint + '?action=popup&subid=' + encodeURIComponent(cfg.subid || '')
                + '&e=' + encodeURIComponent(event)
                + (event === 'close' ? '' : '&v=' + encodeURIComponent(variant))
                + '&_=' + Date.now();
            beacon(q);
        }

        function close() {
            report('close');
            detach();
        }
        function detach() {
            document.removeEventListener('keydown', onKey);
            unlockScroll();
            if (host.parentNode) { host.parentNode.removeChild(host); }
            try {
                if (previousFocus && previousFocus.isConnected && typeof previousFocus.focus === 'function') {
                    previousFocus.focus({ preventScroll: true });
                }
            } catch (e) {}
        }
        function onKey(e) { if (e.key === 'Escape' || e.keyCode === 27) { close(); } }

        root.querySelector('.opp-close').addEventListener('click', close);
        root.addEventListener('click', function (e) { if (e.target === root) { close(); } });
        document.addEventListener('keydown', onKey);
        if (btn) {
            btn.addEventListener('click', function () {
                report('click');
                storeSet('orbitra_pp', String(Date.now()), Math.max(1, (cfg.frequencyHours || 24) * 3600));
            });
        }

        (document.body || document.documentElement).appendChild(host);
        // Frequency is written at SHOW time: a visitor who never saw it (left
        // before the gates opened) deserves one on the next page.
        storeSet('orbitra_pp', String(Date.now()), Math.max(1, (cfg.frequencyHours || 24) * 3600));
        report('shown');
    }

    // === Gates ==============================================================
    function arm(cfg) {
        var needPointer = !!cfg.requireActivity;
        var seen = { pointer: false, scroll: false, key: false, exit: false, depth: false };

        function onPointer() { seen.pointer = true; }
        function onScroll() { seen.scroll = true; dwellDeep(); }
        function onKey() { seen.key = true; }
        function onExit(e) {
            // Desktop-only trigger: the cursor leaving through the TOP of the
            // viewport. clientY <= 10 filters the bottom/side leaks.
            if (e.clientY !== undefined && e.clientY <= 10) { seen.exit = true; }
        }
        function dwellDeep() {
            if (!cfg.scrollDepth) { return; }
            try {
                var d = document.documentElement, b = document.body || {};
                var h = Math.max(d.scrollHeight || 0, b.scrollHeight || 0, d.offsetHeight || 0);
                var v = window.innerHeight || d.clientHeight || 0;
                var y = window.pageYOffset || d.scrollTop || 0;
                if (h > v && Math.round(((y + v) / h) * 100) >= cfg.scrollDepth) { seen.depth = true; }
            } catch (e) {}
        }

        try {
            document.addEventListener('mousemove', onPointer, { passive: true });
            document.addEventListener('touchstart', onPointer, { passive: true });
            document.addEventListener('pointerdown', onPointer, { passive: true });
            window.addEventListener('scroll', onScroll, { passive: true });
            document.addEventListener('keydown', onKey);
            if (cfg.exitIntent && window.matchMedia && matchMedia('(pointer: fine)').matches) {
                document.addEventListener('mouseout', onExit);
            }
        } catch (e) {}

        // Two DIFFERENT types, one of them pointer/touch — scroll or keyboard
        // alone never qualify (scripts fake those far too easily; same rule as
        // the pointer_activity hint). Scroll-depth and exit-intent are
        // triggers of their own, but with "wait for activity" on they still
        // need the pointer half.
        // With "wait for activity" off, the delay alone is what was asked for.
        function checkActivity() {
            if (!needPointer) { return true; }
            // A scripted scroll to the trigger depth must not open the gate on
            // its own: scroll depth and exit intent still need a real pointer.
            if (seen.depth || seen.exit) { return seen.pointer; }
            return seen.pointer && (seen.scroll || seen.key);
        }

        var delayLeft = (cfg.delay || 1) * 1000;
        var elapsedBefore = 0;
        var last = Date.now();
        var poll = setInterval(function () {
            var now = Date.now();
            if (document.hidden !== true) { elapsedBefore += now - last; }
            last = now;
            if (elapsedBefore < delayLeft) { return; }
            if (isTypingInForm()) { return; }
            if (checkActivity()) {
                clearInterval(poll);
                var fire = function () {
                    if (isTypingInForm()) {
                        setTimeout(function () {
                            if (!document.getElementById('opp-root') && !isTypingInForm()) { show(cfg); }
                        }, 1000);
                        return;
                    }
                    show(cfg);
                };
                if (document.hidden === true) {
                    document.addEventListener('visibilitychange', function onVis() {
                        if (document.hidden !== true) {
                            document.removeEventListener('visibilitychange', onVis);
                            fire();
                        }
                    });
                } else {
                    fire();
                }
            }
        }, 400);
        // Hard stop: a visitor who stays 10 minutes without qualifying never
        // gets a popup from this page load.
        setTimeout(function () { clearInterval(poll); }, 10 * 60 * 1000);
    }

    function boot() {
        var cfg = config();
        if (!cfg || !cfg.subid || !cfg.offer || !cfg.endpoint) { return; }
        if (document.getElementById('opp-root')) { return; }
        if (!frequencyOk(cfg)) { return; }
        arm(cfg);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
