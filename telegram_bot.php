<?php
/**
 * Telegram Bot Webhook Handler
 * Receives updates from Telegram and processes bot commands
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core/telegram_api.php';
require_once __DIR__ . '/core/url_guard.php';
// Money in the bot's messages is in the tracker's currency, with its
// sign (CurrencyRates::trackerSymbol); a hard-coded dollar read wrong on
// every install that is not in USD.
require_once __DIR__ . '/core/CurrencyRates.php';
// The times the bot prints are the panel's, not the server's clock
// (AdminPushNotify::panelClock): this file runs from the webhook and the
// poller, which never set PHP's timezone.
require_once __DIR__ . '/core/AdminPushNotify.php';

// The bot quotes the running version in /start. config.php does not pull
// version.php in, so without this every welcome said the '0.9.2.9' fallback
// — which also made it impossible to tell from a chat whether a server was
// running this code at all.
if (!defined('ORBITRA_VERSION') && is_file(__DIR__ . '/version.php')) {
    require_once __DIR__ . '/version.php';
}

// Bot translations
function botText($lang, $key, $params = [])
{
    $version = defined('ORBITRA_VERSION') ? ORBITRA_VERSION : '0.9.2.9';
    $texts = [
        'ru' => [
            'welcome' => "🚀 *Добро пожаловать в Orbitra v{version} Bot!*\n\nЯ помогу отслеживать статистику ваших кампаний.\n\nДоступные команды:\n/stats — Статистика за сегодня\n/stats 7d — За последние 7 дней\n/campaigns — Активные кампании\n/campaign ID — Стата по кампании\n/top — ТОП-5 по доходу\n/conversions — Последние конверсии\n/notify on|off — Уведомления\n/daily on|off — Ежедневная сводка\n/weekly on|off — Недельная сводка\n/monthly on|off — Месячная сводка\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Язык бота\n/help — Справка\n/allow ID — Авторизовать чат",
            'help' => "📖 *Доступные команды:*\n\n/stats — Статистика за сегодня\n/stats 1d|7d|30d — За период\n/stats yesterday — За вчера\n/campaigns — Список кампаний\n/campaign ID — Детали кампании\n/top — ТОП-5 кампаний\n/conversions — Последние 10 конверсий\n/notify on|off — Уведомления о конверсиях\n/daily on|off — Ежедневная сводка\n/weekly on|off — Недельная сводка\n/monthly on|off — Месячная сводка\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Сменить язык\n/allow ID — Авторизовать чат",
            'stats_title' => "📊 *Статистика: {period}*",
            'clicks' => "Кликов",
            'unique_clicks' => "Уникальных",
            'conversions' => "Конверсий",
            'revenue' => "Доход",
            'cost' => "Расход",
            'profit' => "Профит",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "Нет данных за этот период.",
            'today' => "Сегодня",
            'yesterday' => "Вчера",
            'last_7d' => "7 дней",
            'last_30d' => "30 дней",
            'campaigns_title' => "📋 *Активные кампании:*",
            'no_campaigns' => "Нет активных кампаний.",
            'campaign_detail' => "📊 *Кампания: {name}*",
            'campaign_not_found' => "❌ Кампания не найдена.",
            'top_title' => "🏆 *ТОП-5 кампаний по доходу (сегодня):*",
            'no_top' => "Нет данных за сегодня.",
            'conversions_title' => "🔔 *Последние конверсии:*",
            'no_conversions' => "Нет конверсий.",
            'notify_on' => "✅ Уведомления о конверсиях *включены*.",
            'notify_off' => "🔕 Уведомления о конверсиях *отключены*.",
            'daily_on' => "✅ Ежедневная сводка *включена*.",
            'daily_off' => "🔕 Ежедневная сводка *отключена*.",
            'lang_set' => "✅ Язык установлен: *Русский*",
            'unknown' => "❓ Неизвестная команда. Используйте /help",
            'not_allowed' => "⛔ Этот чат не подключён к Orbitra. В панели откройте Уведомления → Telegram → «Подключить чат» и отправьте боту код: /start КОД",
            'allow_usage' => "Использование: /allow <chat_id>",
            'allow_ok' => "✅ Чат {chat_id} добавлен в список допущенных.",
            'new_conversion' => "🔔 *Новая конверсия!*\n\n📊 Кампания: *{campaign}*\n📌 Статус: `{status}`\n💰 Сумма: *{payout} {currency}*\n🌍 Страна: {country}\n🕐 Время: {time}",
            'unmatched_postback' => "⚠️ *Постбэк без привязки к клику*\n\n❗ Причина: {reason}\n🔑 SubID: `{subid}`\n📌 Статус: `{status}`\n💰 Сумма: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Время: {time}\n\nПроверьте журнал: Логи → Входящие постбэки",
            'daily_summary' => "📊 *Ежедневная сводка — {date}*",
            'status' => "Статус",
            'payout' => "Выплата",
            'campaign' => "Кампания",
            'country' => "Страна",
            'sources_title' => "🌐 *Источники трафика:*",
            'sources_empty' => "📭 Нет источников с URL.\n\nДобавьте источники в панели Orbitra.",
            'sources_checking' => "🔄 Проверяю все источники...",
            'sources_summary' => "📊 Итого: {ok} OK, {errors} с ошибкой",
            'lang_prompt' => "🌐 Текущий язык: *{lang}*
Выберите язык:",
            'lang_invalid' => "❌ Неизвестный язык: {arg}.
Доступны: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Уведомления о конверсиях сейчас *включены*.",
            'notify_status_off' => "🔔 Уведомления о конверсиях сейчас *отключены*.",
            'daily_status_on' => "📊 Ежедневная сводка сейчас *включена*.",
            'daily_status_off' => "📊 Ежедневная сводка сейчас *отключена*.",
            'weekly_on' => "✅ Недельная сводка *включена*.",
            'weekly_off' => "🔕 Недельная сводка *отключена*.",
            'monthly_on' => "✅ Месячная сводка *включена*.",
            'monthly_off' => "🔕 Месячная сводка *отключена*.",
            'weekly_status_on' => "📊 Недельная сводка сейчас *включена*.",
            'weekly_status_off' => "📊 Недельная сводка сейчас *отключена*.",
            'monthly_status_on' => "📊 Месячная сводка сейчас *включена*.",
            'monthly_status_off' => "📊 Месячная сводка сейчас *отключена*.",
            'weekly_summary' => "📊 *Итоги недели — {date}*",
            'monthly_summary' => "📊 *Итоги месяца — {date}*",
            'btn_enable' => "✅ Включить",
            'btn_disable' => "🔕 Отключить",
            'notify_statuses_line' => "📌 Статусы: *{list}*",
            'notify_statuses_all' => "все",
            'notify_statuses_hint' => "✅ — приходит. Нажмите статус, чтобы выключить или включить его. Последний включённый статус выключить нельзя: чтобы не получать ничего, отключите уведомления.",
            'btn_all_statuses' => "Все статусы",
            'st_sale' => "Продажа / апрув",
            'st_deposit' => "Депозит",
            'st_registration' => "Регистрация",
            'st_hold' => "Лид / холд",
            'st_rejected' => "Отклонено",
            'st_trash' => "Треш",
            'daily_top' => "🏆 Топ кампаний:",
            'daily_top_creatives' => "🎬 Топ креативов:",
            'daily_worst_creatives' => "🧊 Антитоп креативов:",
            'creative_burnout' => "🔥 Выгорание: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Статистика за сегодня / 7д / 30д",
            'cmd_campaigns' => "📋 Активные кампании",
            'cmd_campaign' => "🔍 Статистика кампании по ID",
            'cmd_top' => "🏆 ТОП-5 кампаний по доходу",
            'cmd_conversions' => "🔔 Последние конверсии",
            'cmd_notify' => "🔔 Уведомления о конверсиях on|off",
            'cmd_daily' => "📊 Ежедневная сводка on|off",
            'cmd_sources' => "🌐 Статус источников трафика",
            'cmd_lang' => "🌐 Сменить язык бота",
            'cmd_help' => "📖 Справка по командам",
            'kbd_hint' => "Выберите команду",
            'menu_stats' => "📊 Статистика",
            'menu_top' => "🏆 Топ",
            'menu_campaigns' => "📋 Кампании",
            'menu_conversions' => "🔔 Конверсии",
            'menu_notify' => "🛎 Уведомления",
            'menu_daily' => "📅 Сводка",
            'menu_lang' => "🌐 Язык",
            'menu_help' => "📖 Помощь",
        ],
        'en' => [
            'welcome' => "🚀 *Welcome to Orbitra v{version} Bot!*\n\nI'll help you track your campaign stats.\n\nAvailable commands:\n/stats — Today's statistics\n/stats 7d — Last 7 days\n/campaigns — Active campaigns\n/campaign ID — Campaign details\n/top — Top 5 by revenue\n/conversions — Recent conversions\n/notify on|off — Notifications\n/daily on|off — Daily summary\n/weekly on|off — Weekly summary\n/monthly on|off — Monthly summary\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Bot language\n/help — Help\n/allow ID — Authorize a chat",
            'help' => "📖 *Available commands:*\n\n/stats — Today's statistics\n/stats 1d|7d|30d — For a period\n/stats yesterday — Yesterday\n/campaigns — Campaign list\n/campaign ID — Campaign details\n/top — Top 5 campaigns\n/conversions — Last 10 conversions\n/notify on|off — Conversion notifications\n/daily on|off — Daily summary report\n/weekly on|off — Weekly summary\n/monthly on|off — Monthly summary\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Change language\n/allow ID — Authorize a chat",
            'stats_title' => "📊 *Statistics: {period}*",
            'clicks' => "Clicks",
            'unique_clicks' => "Unique",
            'conversions' => "Conversions",
            'revenue' => "Revenue",
            'cost' => "Cost",
            'profit' => "Profit",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "No data for this period.",
            'today' => "Today",
            'yesterday' => "Yesterday",
            'last_7d' => "7 days",
            'last_30d' => "30 days",
            'campaigns_title' => "📋 *Active campaigns:*",
            'no_campaigns' => "No active campaigns.",
            'campaign_detail' => "📊 *Campaign: {name}*",
            'campaign_not_found' => "❌ Campaign not found.",
            'top_title' => "🏆 *Top 5 campaigns by revenue (today):*",
            'no_top' => "No data for today.",
            'conversions_title' => "🔔 *Recent conversions:*",
            'no_conversions' => "No conversions.",
            'notify_on' => "✅ Conversion notifications *enabled*.",
            'notify_off' => "🔕 Conversion notifications *disabled*.",
            'daily_on' => "✅ Daily summary *enabled*.",
            'daily_off' => "🔕 Daily summary *disabled*.",
            'lang_set' => "✅ Language set: *English*",
            'unknown' => "❓ Unknown command. Use /help",
            'not_allowed' => "⛔ This chat is not connected to Orbitra. In the panel open Notifications → Telegram → “Connect a chat” and send the bot the code: /start CODE",
            'allow_usage' => "Usage: /allow <chat_id>",
            'allow_ok' => "✅ Chat {chat_id} added to the allowed list.",
            'new_conversion' => "🔔 *New Conversion!*\n\n📊 Campaign: *{campaign}*\n📌 Status: `{status}`\n💰 Amount: *{payout} {currency}*\n🌍 Country: {country}\n🕐 Time: {time}",
            'unmatched_postback' => "⚠️ *Unmatched Postback*\n\n❗ Reason: {reason}\n🔑 SubID: `{subid}`\n📌 Status: `{status}`\n💰 Amount: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Time: {time}\n\nCheck the journal: Logs → Incoming Postbacks",
            'daily_summary' => "📊 *Daily Summary — {date}*",
            'status' => "Status",
            'payout' => "Payout",
            'campaign' => "Campaign",
            'country' => "Country",
            'sources_title' => "🌐 *Traffic Sources:*",
            'sources_empty' => "📭 No sources with URL.\n\nAdd sources in Orbitra panel.",
            'sources_checking' => "🔄 Checking all sources...",
            'sources_summary' => "📊 Total: {ok} OK, {errors} with errors",
            'lang_prompt' => "🌐 Current language: *{lang}*
Pick a language:",
            'lang_invalid' => "❌ Unknown language: {arg}.
Available: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Conversion notifications are currently *enabled*.",
            'notify_status_off' => "🔔 Conversion notifications are currently *disabled*.",
            'daily_status_on' => "📊 The daily summary is currently *enabled*.",
            'daily_status_off' => "📊 The daily summary is currently *disabled*.",
            'weekly_on' => "✅ Weekly summary *enabled*.",
            'weekly_off' => "🔕 Weekly summary *disabled*.",
            'monthly_on' => "✅ Monthly summary *enabled*.",
            'monthly_off' => "🔕 Monthly summary *disabled*.",
            'weekly_status_on' => "📊 The weekly summary is currently *enabled*.",
            'weekly_status_off' => "📊 The weekly summary is currently *disabled*.",
            'monthly_status_on' => "📊 The monthly summary is currently *enabled*.",
            'monthly_status_off' => "📊 The monthly summary is currently *disabled*.",
            'weekly_summary' => "📊 *Weekly summary — {date}*",
            'monthly_summary' => "📊 *Monthly summary — {date}*",
            'btn_enable' => "✅ Enable",
            'btn_disable' => "🔕 Disable",
            'notify_statuses_line' => "📌 Statuses: *{list}*",
            'notify_statuses_all' => "all",
            'notify_statuses_hint' => "✅ means it arrives. Tap a status to switch it off or on. The last one cannot be switched off: to get nothing, disable notifications.",
            'btn_all_statuses' => "All statuses",
            'st_sale' => "Sale / approve",
            'st_deposit' => "Deposit",
            'st_registration' => "Registration",
            'st_hold' => "Lead / hold",
            'st_rejected' => "Rejected",
            'st_trash' => "Trash",
            'daily_top' => "🏆 Top campaigns:",
            'daily_top_creatives' => "🎬 Top creatives:",
            'daily_worst_creatives' => "🧊 Worst creatives:",
            'creative_burnout' => "🔥 Burnout: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Stats for today / 7d / 30d",
            'cmd_campaigns' => "📋 Active campaigns",
            'cmd_campaign' => "🔍 Campaign stats by ID",
            'cmd_top' => "🏆 Top 5 campaigns by revenue",
            'cmd_conversions' => "🔔 Recent conversions",
            'cmd_notify' => "🔔 Conversion notifications on|off",
            'cmd_daily' => "📊 Daily summary on|off",
            'cmd_sources' => "🌐 Traffic sources status",
            'cmd_lang' => "🌐 Change bot language",
            'cmd_help' => "📖 Command help",
            'kbd_hint' => "Pick a command",
            'menu_stats' => "📊 Stats",
            'menu_top' => "🏆 Top",
            'menu_campaigns' => "📋 Campaigns",
            'menu_conversions' => "🔔 Conversions",
            'menu_notify' => "🛎 Alerts",
            'menu_daily' => "📅 Daily",
            'menu_lang' => "🌐 Language",
            'menu_help' => "📖 Help",
        ],
        'uk' => [
            'welcome' => "🚀 *Ласкаво просимо до Orbitra v{version} Bot!*\n\nЯ допоможу відстежувати статистику ваших кампаній.\n\nДоступні команди:\n/stats — Статистика за сьогодні\n/stats 7d — За останні 7 днів\n/campaigns — Активні кампанії\n/campaign ID — Стата по кампанії\n/top — ТОП-5 за доходом\n/conversions — Останні конверсії\n/notify on|off — Сповіщення\n/daily on|off — Щоденне зведення\n/weekly on|off — Тижневе зведення\n/monthly on|off — Місячне зведення\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Мова бота\n/help — Довідка\n/allow ID — Дозволити чат",
            'help' => "📖 *Доступні команди:*\n\n/stats — Статистика за сьогодні\n/stats 1d|7d|30d — За період\n/stats yesterday — За вчора\n/campaigns — Список кампаній\n/campaign ID — Деталі кампанії\n/top — ТОП-5 кампаній\n/conversions — Останні 10 конверсій\n/notify on|off — Сповіщення про конверсії\n/daily on|off — Щоденне зведення\n/weekly on|off — Тижневе зведення\n/monthly on|off — Місячне зведення\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Змінити мову",
            'stats_title' => "📊 *Статистика: {period}*",
            'clicks' => "Кліків",
            'unique_clicks' => "Унікальних",
            'conversions' => "Конверсій",
            'revenue' => "Дохід",
            'cost' => "Витрати",
            'profit' => "Профіт",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "Немає даних за цей період.",
            'today' => "Сьогодні",
            'yesterday' => "Вчора",
            'last_7d' => "7 днів",
            'last_30d' => "30 днів",
            'campaigns_title' => "📋 *Активні кампанії:*",
            'no_campaigns' => "Немає активних кампаній.",
            'campaign_detail' => "📊 *Кампанія: {name}*",
            'campaign_not_found' => "❌ Кампанію не знайдено.",
            'top_title' => "🏆 *ТОП-5 кампаній за доходом (сьогодні):*",
            'no_top' => "Немає даних за сьогодні.",
            'conversions_title' => "🔔 *Останні конверсії:*",
            'no_conversions' => "Немає конверсій.",
            'notify_on' => "✅ Сповіщення про конверсії *увімкнені*.",
            'notify_off' => "🔕 Сповіщення про конверсії *вимкнені*.",
            'daily_on' => "✅ Щоденне зведення *увімкнено*.",
            'daily_off' => "🔕 Щоденне зведення *вимкнено*.",
            'lang_set' => "✅ Мову встановлено: *Українська*",
            'unknown' => "❓ Невідома команда. Використовуйте /help",
            'new_conversion' => "🔔 *Нова конверсія!*\n\n📊 Кампанія: *{campaign}*\n📌 Статус: `{status}`\n💰 Сума: *{payout} {currency}*\n🌍 Країна: {country}\n🕐 Час: {time}",
            'unmatched_postback' => "⚠️ *Постбек без прив'язки до кліку*\n\n❗ Причина: {reason}\n🔑 SubID: `{subid}`\n📌 Статус: `{status}`\n💰 Сума: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Час: {time}\n\nПеревірте журнал: Логи → Вхідні постбеки",
            'daily_summary' => "📊 *Щоденне зведення — {date}*",
            'status' => "Статус",
            'payout' => "Виплата",
            'campaign' => "Кампанія",
            'country' => "Країна",
            'sources_title' => "🌐 *Джерела трафіку:*",
            'sources_empty' => "📭 Немає джерел з URL.\n\nДодайте джерела в панелі Orbitra.",
            'sources_checking' => "🔄 Перевіряю всі джерела...",
            'sources_summary' => "📊 Разом: {ok} OK, {errors} з помилкою",
            'lang_prompt' => "🌐 Поточна мова: *{lang}*
Виберіть мову:",
            'lang_invalid' => "❌ Невідома мова: {arg}.
Доступні: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Сповіщення про конверсії зараз *увімкнені*.",
            'notify_status_off' => "🔔 Сповіщення про конверсії зараз *вимкнені*.",
            'daily_status_on' => "📊 Щоденне зведення зараз *увімкнено*.",
            'daily_status_off' => "📊 Щоденне зведення зараз *вимкнено*.",
            'weekly_on' => "✅ Тижневе зведення *увімкнено*.",
            'weekly_off' => "🔕 Тижневе зведення *вимкнено*.",
            'monthly_on' => "✅ Місячне зведення *увімкнено*.",
            'monthly_off' => "🔕 Місячне зведення *вимкнено*.",
            'weekly_status_on' => "📊 Тижневе зведення зараз *увімкнено*.",
            'weekly_status_off' => "📊 Тижневе зведення зараз *вимкнено*.",
            'monthly_status_on' => "📊 Місячне зведення зараз *увімкнено*.",
            'monthly_status_off' => "📊 Місячне зведення зараз *вимкнено*.",
            'weekly_summary' => "📊 *Підсумки тижня — {date}*",
            'monthly_summary' => "📊 *Підсумки місяця — {date}*",
            'btn_enable' => "✅ Увімкнути",
            'btn_disable' => "🔕 Вимкнути",
            'notify_statuses_line' => "📌 Статуси: *{list}*",
            'notify_statuses_all' => "усі",
            'notify_statuses_hint' => "✅ — приходить. Натисніть статус, щоб вимкнути або ввімкнути його. Останній увімкнений статус вимкнути не можна: щоб не отримувати нічого, вимкніть сповіщення.",
            'btn_all_statuses' => "Усі статуси",
            'st_sale' => "Продаж / апрув",
            'st_deposit' => "Депозит",
            'st_registration' => "Реєстрація",
            'st_hold' => "Лід / холд",
            'st_rejected' => "Відхилено",
            'st_trash' => "Треш",
            'daily_top' => "🏆 Топ кампаній:",
            'daily_top_creatives' => "🎬 Топ креативів:",
            'daily_worst_creatives' => "🧊 Антитоп креативів:",
            'creative_burnout' => "🔥 Вигорання: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Статистика за сьогодні / 7д / 30д",
            'cmd_campaigns' => "📋 Активні кампанії",
            'cmd_campaign' => "🔍 Статистика кампанії за ID",
            'cmd_top' => "🏆 ТОП-5 кампаній за доходом",
            'cmd_conversions' => "🔔 Останні конверсії",
            'cmd_notify' => "🔔 Сповіщення про конверсії on|off",
            'cmd_daily' => "📊 Щоденне зведення on|off",
            'cmd_sources' => "🌐 Статус джерел трафіку",
            'cmd_lang' => "🌐 Змінити мову бота",
            'cmd_help' => "📖 Довідка по командах",
            'kbd_hint' => "Виберіть команду",
            'menu_stats' => "📊 Статистика",
            'menu_top' => "🏆 Топ",
            'menu_campaigns' => "📋 Кампанії",
            'menu_conversions' => "🔔 Конверсії",
            'menu_notify' => "🛎 Повідомлення",
            'menu_daily' => "📅 Зведення",
            'menu_lang' => "🌐 Мова",
            'menu_help' => "📖 Довідка",
            'not_allowed' => "⛔ Цей чат не підключено до Orbitra. У панелі відкрийте Сповіщення → Telegram → «Підключити чат» і надішліть боту код: /start КОД",
            'allow_usage' => "Використання: /allow <chat_id>",
            'allow_ok' => "✅ Чат {chat_id} додано до списку дозволених.",
        ],
        'es' => [
            'welcome' => "🚀 *¡Bienvenido a Orbitra v{version} Bot!*\n\nTe ayudaré a seguir las estadísticas de tus campañas.\n\nComandos disponibles:\n/stats — Estadísticas de hoy\n/stats 7d — Últimos 7 días\n/campaigns — Campañas activas\n/campaign ID — Detalles de la campaña\n/top — Top 5 por ingresos\n/conversions — Conversiones recientes\n/notify on|off — Notificaciones\n/daily on|off — Resumen diario\n/weekly on|off — Resumen semanal\n/monthly on|off — Resumen mensual\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Idioma del bot\n/help — Ayuda\n/allow ID — Autorizar un chat",
            'help' => "📖 *Comandos disponibles:*\n\n/stats — Estadísticas de hoy\n/stats 1d|7d|30d — Por período\n/stats yesterday — Ayer\n/campaigns — Lista de campañas\n/campaign ID — Detalles de la campaña\n/top — Top 5 campañas\n/conversions — Últimas 10 conversiones\n/notify on|off — Notificaciones de conversiones\n/daily on|off — Resumen diario\n/weekly on|off — Resumen semanal\n/monthly on|off — Resumen mensual\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Cambiar idioma",
            'stats_title' => "📊 *Estadísticas: {period}*",
            'clicks' => "Clics",
            'unique_clicks' => "Únicos",
            'conversions' => "Conversiones",
            'revenue' => "Ingresos",
            'cost' => "Costo",
            'profit' => "Beneficio",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "No hay datos para este período.",
            'today' => "Hoy",
            'yesterday' => "Ayer",
            'last_7d' => "7 días",
            'last_30d' => "30 días",
            'campaigns_title' => "📋 *Campañas activas:*",
            'no_campaigns' => "No hay campañas activas.",
            'campaign_detail' => "📊 *Campaña: {name}*",
            'campaign_not_found' => "❌ Campaña no encontrada.",
            'top_title' => "🏆 *Top 5 campañas por ingresos (hoy):*",
            'no_top' => "No hay datos de hoy.",
            'conversions_title' => "🔔 *Conversiones recientes:*",
            'no_conversions' => "No hay conversiones.",
            'notify_on' => "✅ Notificaciones de conversiones *activadas*.",
            'notify_off' => "🔕 Notificaciones de conversiones *desactivadas*.",
            'daily_on' => "✅ Resumen diario *activado*.",
            'daily_off' => "🔕 Resumen diario *desactivado*.",
            'lang_set' => "✅ Idioma establecido: *Español*",
            'unknown' => "❓ Comando desconocido. Usa /help",
            'new_conversion' => "🔔 *¡Nueva conversión!*\n\n📊 Campaña: *{campaign}*\n📌 Estado: `{status}`\n💰 Importe: *{payout} {currency}*\n🌍 País: {country}\n🕐 Hora: {time}",
            'unmatched_postback' => "⚠️ *Postback sin clic asociado*\n\n❗ Motivo: {reason}\n🔑 SubID: `{subid}`\n📌 Estado: `{status}`\n💰 Importe: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Hora: {time}\n\nRevise el registro: Logs → Postbacks entrantes",
            'daily_summary' => "📊 *Resumen diario — {date}*",
            'status' => "Estado",
            'payout' => "Pago",
            'campaign' => "Campaña",
            'country' => "País",
            'sources_title' => "🌐 *Fuentes de tráfico:*",
            'sources_empty' => "📭 No hay fuentes con URL.\n\nAñade fuentes en el panel de Orbitra.",
            'sources_checking' => "🔄 Comprobando todas las fuentes...",
            'sources_summary' => "📊 Total: {ok} OK, {errors} con errores",
            'lang_prompt' => "🌐 Idioma actual: *{lang}*
Elige un idioma:",
            'lang_invalid' => "❌ Idioma desconocido: {arg}.
Disponibles: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Las notificaciones de conversiones están *activadas*.",
            'notify_status_off' => "🔔 Las notificaciones de conversiones están *desactivadas*.",
            'daily_status_on' => "📊 El resumen diario está *activado*.",
            'daily_status_off' => "📊 El resumen diario está *desactivado*.",
            'weekly_on' => "✅ Resumen semanal *activado*.",
            'weekly_off' => "🔕 Resumen semanal *desactivado*.",
            'monthly_on' => "✅ Resumen mensual *activado*.",
            'monthly_off' => "🔕 Resumen mensual *desactivado*.",
            'weekly_status_on' => "📊 El resumen semanal está actualmente *activado*.",
            'weekly_status_off' => "📊 El resumen semanal está actualmente *desactivado*.",
            'monthly_status_on' => "📊 El resumen mensual está actualmente *activado*.",
            'monthly_status_off' => "📊 El resumen mensual está actualmente *desactivado*.",
            'weekly_summary' => "📊 *Resumen semanal — {date}*",
            'monthly_summary' => "📊 *Resumen mensual — {date}*",
            'btn_enable' => "✅ Activar",
            'btn_disable' => "🔕 Desactivar",
            'notify_statuses_line' => "📌 Estados: *{list}*",
            'notify_statuses_all' => "todos",
            'notify_statuses_hint' => "✅ = llega. Toca un estado para desactivarlo o activarlo. El último no se puede desactivar: para no recibir nada, desactiva las notificaciones.",
            'btn_all_statuses' => "Todos los estados",
            'st_sale' => "Venta / aprobado",
            'st_deposit' => "Depósito",
            'st_registration' => "Registro",
            'st_hold' => "Lead / hold",
            'st_rejected' => "Rechazado",
            'st_trash' => "Basura",
            'daily_top' => "🏆 Mejores campañas:",
            'daily_top_creatives' => "🎬 Mejores creativos:",
            'daily_worst_creatives' => "🧊 Peores creativos:",
            'creative_burnout' => "🔥 Quemado: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Estadísticas de hoy / 7d / 30d",
            'cmd_campaigns' => "📋 Campañas activas",
            'cmd_campaign' => "🔍 Estadísticas de campaña por ID",
            'cmd_top' => "🏆 Top 5 campañas por ingresos",
            'cmd_conversions' => "🔔 Conversiones recientes",
            'cmd_notify' => "🔔 Notificaciones de conversiones on|off",
            'cmd_daily' => "📊 Resumen diario on|off",
            'cmd_sources' => "🌐 Estado de fuentes de tráfico",
            'cmd_lang' => "🌐 Cambiar idioma del bot",
            'cmd_help' => "📖 Ayuda de comandos",
            'kbd_hint' => "Elige un comando",
            'menu_stats' => "📊 Estadísticas",
            'menu_top' => "🏆 Top",
            'menu_campaigns' => "📋 Campañas",
            'menu_conversions' => "🔔 Conversiones",
            'menu_notify' => "🛎 Alertas",
            'menu_daily' => "📅 Resumen",
            'menu_lang' => "🌐 Idioma",
            'menu_help' => "📖 Ayuda",
            'not_allowed' => "⛔ Este chat no está conectado a Orbitra. En el panel abre Notificaciones → Telegram → «Conectar un chat» y envía al bot el código: /start CÓDIGO",
            'allow_usage' => "Uso: /allow <chat_id>",
            'allow_ok' => "✅ Chat {chat_id} añadido a la lista de permitidos.",
        ],
        'zh' => [
            'welcome' => "🚀 *欢迎使用 Orbitra v{version} 机器人！*\n\n我将帮助您跟踪广告系列的统计数据。\n\n可用命令：\n/stats — 今日统计\n/stats 7d — 最近 7 天\n/campaigns — 活动中的广告系列\n/campaign ID — 广告系列详情\n/top — 收入前 5 名\n/conversions — 最近转化\n/notify on|off — 通知\n/daily on|off — 每日汇总\n/weekly on|off — 每周汇总\n/monthly on|off — 每月汇总\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — 机器人语言\n/help — 帮助\n/allow ID — 授权聊天",
            'help' => "📖 *可用命令：*\n\n/stats — 今日统计\n/stats 1d|7d|30d — 按周期\n/stats yesterday — 昨日\n/campaigns — 广告系列列表\n/campaign ID — 广告系列详情\n/top — 前 5 名广告系列\n/conversions — 最近 10 次转化\n/notify on|off — 转化通知\n/daily on|off — 每日汇总报告\n/weekly on|off — 每周汇总\n/monthly on|off — 每月汇总\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — 更改语言",
            'stats_title' => "📊 *统计：{period}*",
            'clicks' => "点击",
            'unique_clicks' => "独立",
            'conversions' => "转化",
            'revenue' => "收入",
            'cost' => "花费",
            'profit' => "利润",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "此期间无数据。",
            'today' => "今天",
            'yesterday' => "昨天",
            'last_7d' => "7 天",
            'last_30d' => "30 天",
            'campaigns_title' => "📋 *活动中的广告系列：*",
            'no_campaigns' => "没有活动中的广告系列。",
            'campaign_detail' => "📊 *广告系列：{name}*",
            'campaign_not_found' => "❌ 未找到广告系列。",
            'top_title' => "🏆 *按收入排名前 5 的广告系列（今日）：*",
            'no_top' => "今日无数据。",
            'conversions_title' => "🔔 *最近转化：*",
            'no_conversions' => "没有转化。",
            'notify_on' => "✅ 转化通知已*开启*。",
            'notify_off' => "🔕 转化通知已*关闭*。",
            'daily_on' => "✅ 每日汇总已*开启*。",
            'daily_off' => "🔕 每日汇总已*关闭*。",
            'lang_set' => "✅ 语言已设置：*中文*",
            'unknown' => "❓ 未知命令。请使用 /help",
            'new_conversion' => "🔔 *新转化！*\n\n📊 广告系列：*{campaign}*\n📌 状态：`{status}`\n💰 金额：*{payout} {currency}*\n🌍 国家：{country}\n🕐 时间：{time}",
            'unmatched_postback' => "⚠️ *未匹配到点击的回传*\n\n❗ 原因：{reason}\n🔑 SubID：`{subid}`\n📌 状态：`{status}`\n💰 金额：*{payout} {currency}*\n🌐 IP：`{ip}`\n🕐 时间：{time}\n\n请在日志 → 入站回传中查看",
            'daily_summary' => "📊 *每日汇总 — {date}*",
            'status' => "状态",
            'payout' => "支出",
            'campaign' => "广告系列",
            'country' => "国家",
            'sources_title' => "🌐 *流量来源：*",
            'sources_empty' => "📭 没有带 URL 的来源。\n\n请在 Orbitra 面板中添加来源。",
            'sources_checking' => "🔄 正在检查所有来源...",
            'sources_summary' => "📊 共计：{ok} 正常，{errors} 出错",
            'lang_prompt' => "🌐 当前语言：*{lang}*
请选择语言：",
            'lang_invalid' => "❌ 未知语言：{arg}。\n可用：ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 转化通知当前已*开启*。",
            'notify_status_off' => "🔔 转化通知当前已*关闭*。",
            'daily_status_on' => "📊 每日汇总当前已*开启*。",
            'daily_status_off' => "📊 每日汇总当前已*关闭*。",
            'weekly_on' => "✅ 每周汇总已*开启*。",
            'weekly_off' => "🔕 每周汇总已*关闭*。",
            'monthly_on' => "✅ 每月汇总已*开启*。",
            'monthly_off' => "🔕 每月汇总已*关闭*。",
            'weekly_status_on' => "📊 每周汇总当前已*开启*。",
            'weekly_status_off' => "📊 每周汇总当前已*关闭*。",
            'monthly_status_on' => "📊 每月汇总当前已*开启*。",
            'monthly_status_off' => "📊 每月汇总当前已*关闭*。",
            'weekly_summary' => "📊 *每周汇总 — {date}*",
            'monthly_summary' => "📊 *每月汇总 — {date}*",
            'btn_enable' => "✅ 开启",
            'btn_disable' => "🔕 关闭",
            'notify_statuses_line' => "📌 状态：*{list}*",
            'notify_statuses_all' => "全部",
            'notify_statuses_hint' => "✅ 表示会收到。点击状态可关闭或开启。最后一个状态无法关闭：若不想接收任何通知，请关闭通知。",
            'btn_all_statuses' => "全部状态",
            'st_sale' => "成交 / 批准",
            'st_deposit' => "充值",
            'st_registration' => "注册",
            'st_hold' => "线索 / 待定",
            'st_rejected' => "已拒绝",
            'st_trash' => "垃圾",
            'daily_top' => "🏆 最佳广告系列：",
            'daily_top_creatives' => "🎬 最佳创意：",
            'daily_worst_creatives' => "🧊 最差创意：",
            'creative_burnout' => "🔥 疲软：{name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 今日 / 7天 / 30天统计",
            'cmd_campaigns' => "📋 活动中的广告系列",
            'cmd_campaign' => "🔍 按 ID 查广告系列统计",
            'cmd_top' => "🏆 收入前 5 名广告系列",
            'cmd_conversions' => "🔔 最近转化",
            'cmd_notify' => "🔔 转化通知 on|off",
            'cmd_daily' => "📊 每日汇总 on|off",
            'cmd_sources' => "🌐 流量来源状态",
            'cmd_lang' => "🌐 更改机器人语言",
            'cmd_help' => "📖 命令帮助",
            'kbd_hint' => "选择命令",
            'menu_stats' => "📊 统计",
            'menu_top' => "🏆 前五",
            'menu_campaigns' => "📋 广告系列",
            'menu_conversions' => "🔔 转化",
            'menu_notify' => "🛎 通知",
            'menu_daily' => "📅 日报",
            'menu_lang' => "🌐 语言",
            'menu_help' => "📖 帮助",
            'not_allowed' => "⛔ 此聊天尚未连接到 Orbitra。请在面板中打开 通知 → Telegram → “连接聊天”，并向机器人发送代码：/start 代码",
            'allow_usage' => "用法：/allow <chat_id>",
            'allow_ok' => "✅ 聊天 {chat_id} 已添加到允许列表。",
        ],
        'fr' => [
            'welcome' => "🚀 *Bienvenue sur Orbitra v{version} Bot !*\n\nJe vais vous aider à suivre les statistiques de vos campagnes.\n\nCommandes disponibles :\n/stats — Statistiques du jour\n/stats 7d — 7 derniers jours\n/campaigns — Campagnes actives\n/campaign ID — Détails de la campagne\n/top — Top 5 par revenu\n/conversions — Conversions récentes\n/notify on|off — Notifications\n/daily on|off — Résumé quotidien\n/weekly on|off — Résumé hebdomadaire\n/monthly on|off — Résumé mensuel\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Langue du bot\n/help — Aide\n/allow ID — Autoriser un chat",
            'help' => "📖 *Commandes disponibles :*\n\n/stats — Statistiques du jour\n/stats 1d|7d|30d — Par période\n/stats yesterday — Hier\n/campaigns — Liste des campagnes\n/campaign ID — Détails de la campagne\n/top — Top 5 des campagnes\n/conversions — 10 dernières conversions\n/notify on|off — Notifications de conversions\n/daily on|off — Résumé quotidien\n/weekly on|off — Résumé hebdomadaire\n/monthly on|off — Résumé mensuel\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Changer de langue",
            'stats_title' => "📊 *Statistiques : {period}*",
            'clicks' => "Clics",
            'unique_clicks' => "Uniques",
            'conversions' => "Conversions",
            'revenue' => "Revenu",
            'cost' => "Coût",
            'profit' => "Profit",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "Aucune donnée pour cette période.",
            'today' => "Aujourd'hui",
            'yesterday' => "Hier",
            'last_7d' => "7 jours",
            'last_30d' => "30 jours",
            'campaigns_title' => "📋 *Campagnes actives :*",
            'no_campaigns' => "Aucune campagne active.",
            'campaign_detail' => "📊 *Campagne : {name}*",
            'campaign_not_found' => "❌ Campagne introuvable.",
            'top_title' => "🏆 *Top 5 des campagnes par revenu (aujourd'hui) :*",
            'no_top' => "Aucune donnée pour aujourd'hui.",
            'conversions_title' => "🔔 *Conversions récentes :*",
            'no_conversions' => "Aucune conversion.",
            'notify_on' => "✅ Notifications de conversions *activées*.",
            'notify_off' => "🔕 Notifications de conversions *désactivées*.",
            'daily_on' => "✅ Résumé quotidien *activé*.",
            'daily_off' => "🔕 Résumé quotidien *désactivé*.",
            'lang_set' => "✅ Langue définie : *Français*",
            'unknown' => "❓ Commande inconnue. Utilisez /help",
            'new_conversion' => "🔔 *Nouvelle conversion !*\n\n📊 Campagne : *{campaign}*\n📌 Statut : `{status}`\n💰 Montant : *{payout} {currency}*\n🌍 Pays : {country}\n🕐 Heure : {time}",
            'unmatched_postback' => "⚠️ *Postback sans clic associé*\n\n❗ Raison : {reason}\n🔑 SubID : `{subid}`\n📌 Statut : `{status}`\n💰 Montant : *{payout} {currency}*\n🌐 IP : `{ip}`\n🕐 Heure : {time}\n\nVérifiez le journal : Journaux → Postbacks entrants",
            'daily_summary' => "📊 *Résumé quotidien — {date}*",
            'status' => "Statut",
            'payout' => "Paiement",
            'campaign' => "Campagne",
            'country' => "Pays",
            'sources_title' => "🌐 *Sources de trafic :*",
            'sources_empty' => "📭 Aucune source avec URL.\n\nAjoutez des sources dans le panneau Orbitra.",
            'sources_checking' => "🔄 Vérification de toutes les sources...",
            'sources_summary' => "📊 Total : {ok} OK, {errors} en erreur",
            'lang_prompt' => "🌐 Langue actuelle : *{lang}*
Choisissez une langue :",
            'lang_invalid' => "❌ Langue inconnue : {arg}.\nDisponibles : ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Les notifications de conversions sont actuellement *activées*.",
            'notify_status_off' => "🔔 Les notifications de conversions sont actuellement *désactivées*.",
            'daily_status_on' => "📊 Le résumé quotidien est actuellement *activé*.",
            'daily_status_off' => "📊 Le résumé quotidien est actuellement *désactivé*.",
            'weekly_on' => "✅ Résumé hebdomadaire *activé*.",
            'weekly_off' => "🔕 Résumé hebdomadaire *désactivé*.",
            'monthly_on' => "✅ Résumé mensuel *activé*.",
            'monthly_off' => "🔕 Résumé mensuel *désactivé*.",
            'weekly_status_on' => "📊 Le résumé hebdomadaire est actuellement *activé*.",
            'weekly_status_off' => "📊 Le résumé hebdomadaire est actuellement *désactivé*.",
            'monthly_status_on' => "📊 Le résumé mensuel est actuellement *activé*.",
            'monthly_status_off' => "📊 Le résumé mensuel est actuellement *désactivé*.",
            'weekly_summary' => "📊 *Résumé hebdomadaire — {date}*",
            'monthly_summary' => "📊 *Résumé mensuel — {date}*",
            'btn_enable' => "✅ Activer",
            'btn_disable' => "🔕 Désactiver",
            'notify_statuses_line' => "📌 Statuts : *{list}*",
            'notify_statuses_all' => "tous",
            'notify_statuses_hint' => "✅ = reçu. Touchez un statut pour le désactiver ou l'activer. Le dernier ne peut pas être désactivé : pour ne rien recevoir, désactivez les notifications.",
            'btn_all_statuses' => "Tous les statuts",
            'st_sale' => "Vente / approuvé",
            'st_deposit' => "Dépôt",
            'st_registration' => "Inscription",
            'st_hold' => "Lead / en attente",
            'st_rejected' => "Rejeté",
            'st_trash' => "Poubelle",
            'daily_top' => "🏆 Meilleures campagnes :",
            'daily_top_creatives' => "🎬 Meilleurs créatifs :",
            'daily_worst_creatives' => "🧊 Pires créatifs :",
            'creative_burnout' => "🔥 Essoufflement : {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Stats du jour / 7j / 30j",
            'cmd_campaigns' => "📋 Campagnes actives",
            'cmd_campaign' => "🔍 Stats d'une campagne par ID",
            'cmd_top' => "🏆 Top 5 campagnes par revenu",
            'cmd_conversions' => "🔔 Conversions récentes",
            'cmd_notify' => "🔔 Notifications de conversions on|off",
            'cmd_daily' => "📊 Résumé quotidien on|off",
            'cmd_sources' => "🌐 État des sources de trafic",
            'cmd_lang' => "🌐 Changer la langue du bot",
            'cmd_help' => "📖 Aide des commandes",
            'kbd_hint' => "Choisissez une commande",
            'menu_stats' => "📊 Stats",
            'menu_top' => "🏆 Top",
            'menu_campaigns' => "📋 Campagnes",
            'menu_conversions' => "🔔 Conversions",
            'menu_notify' => "🛎 Alertes",
            'menu_daily' => "📅 Résumé",
            'menu_lang' => "🌐 Langue",
            'menu_help' => "📖 Aide",
            'not_allowed' => "⛔ Ce chat n’est pas connecté à Orbitra. Dans le panneau, ouvrez Notifications → Telegram → « Connecter un chat » et envoyez au bot le code : /start CODE",
            'allow_usage' => "Utilisation : /allow <chat_id>",
            'allow_ok' => "✅ Le chat {chat_id} a été ajouté à la liste autorisée.",
        ],
        'de' => [
            'welcome' => "🚀 *Willkommen beim Orbitra v{version} Bot!*\n\nIch helfe dir, die Statistiken deiner Kampagnen zu verfolgen.\n\nVerfügbare Befehle:\n/stats — Statistik für heute\n/stats 7d — Letzte 7 Tage\n/campaigns — Aktive Kampagnen\n/campaign ID — Kampagnendetails\n/top — Top 5 nach Umsatz\n/conversions — Letzte Conversions\n/notify on|off — Benachrichtigungen\n/daily on|off — Tägliche Zusammenfassung\n/weekly on|off — Wochenzusammenfassung\n/monthly on|off — Monatszusammenfassung\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Bot-Sprache\n/help — Hilfe\n/allow ID — Chat autorisieren",
            'help' => "📖 *Verfügbare Befehle:*\n\n/stats — Statistik für heute\n/stats 1d|7d|30d — Für einen Zeitraum\n/stats yesterday — Gestern\n/campaigns — Kampagnenliste\n/campaign ID — Kampagnendetails\n/top — Top 5 Kampagnen\n/conversions — Letzte 10 Conversions\n/notify on|off — Conversion-Benachrichtigungen\n/daily on|off — Tägliche Zusammenfassung\n/weekly on|off — Wochenzusammenfassung\n/monthly on|off — Monatszusammenfassung\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Sprache ändern",
            'stats_title' => "📊 *Statistik: {period}*",
            'clicks' => "Klicks",
            'unique_clicks' => "Eindeutige",
            'conversions' => "Conversions",
            'revenue' => "Umsatz",
            'cost' => "Kosten",
            'profit' => "Gewinn",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "Keine Daten für diesen Zeitraum.",
            'today' => "Heute",
            'yesterday' => "Gestern",
            'last_7d' => "7 Tage",
            'last_30d' => "30 Tage",
            'campaigns_title' => "📋 *Aktive Kampagnen:*",
            'no_campaigns' => "Keine aktiven Kampagnen.",
            'campaign_detail' => "📊 *Kampagne: {name}*",
            'campaign_not_found' => "❌ Kampagne nicht gefunden.",
            'top_title' => "🏆 *Top 5 Kampagnen nach Umsatz (heute):*",
            'no_top' => "Keine Daten für heute.",
            'conversions_title' => "🔔 *Letzte Conversions:*",
            'no_conversions' => "Keine Conversions.",
            'notify_on' => "✅ Conversion-Benachrichtigungen *aktiviert*.",
            'notify_off' => "🔕 Conversion-Benachrichtigungen *deaktiviert*.",
            'daily_on' => "✅ Tägliche Zusammenfassung *aktiviert*.",
            'daily_off' => "🔕 Tägliche Zusammenfassung *deaktiviert*.",
            'lang_set' => "✅ Sprache eingestellt: *Deutsch*",
            'unknown' => "❓ Unbekannter Befehl. Verwende /help",
            'new_conversion' => "🔔 *Neue Conversion!*\n\n📊 Kampagne: *{campaign}*\n📌 Status: `{status}`\n💰 Betrag: *{payout} {currency}*\n🌍 Land: {country}\n🕐 Zeit: {time}",
            'unmatched_postback' => "⚠️ *Postback ohne zugeordneten Klick*\n\n❗ Grund: {reason}\n🔑 SubID: `{subid}`\n📌 Status: `{status}`\n💰 Betrag: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Zeit: {time}\n\nProtokoll prüfen: Logs → Eingehende Postbacks",
            'daily_summary' => "📊 *Tägliche Zusammenfassung — {date}*",
            'status' => "Status",
            'payout' => "Auszahlung",
            'campaign' => "Kampagne",
            'country' => "Land",
            'sources_title' => "🌐 *Traffic-Quellen:*",
            'sources_empty' => "📭 Keine Quellen mit URL.\n\nFüge Quellen im Orbitra-Panel hinzu.",
            'sources_checking' => "🔄 Überprüfe alle Quellen...",
            'sources_summary' => "📊 Gesamt: {ok} OK, {errors} mit Fehler",
            'lang_prompt' => "🌐 Aktuelle Sprache: *{lang}*
Sprache wählen:",
            'lang_invalid' => "❌ Unbekannte Sprache: {arg}.\nVerfügbar: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Conversion-Benachrichtigungen sind derzeit *aktiviert*.",
            'notify_status_off' => "🔔 Conversion-Benachrichtigungen sind derzeit *deaktiviert*.",
            'daily_status_on' => "📊 Die tägliche Zusammenfassung ist derzeit *aktiviert*.",
            'daily_status_off' => "📊 Die tägliche Zusammenfassung ist derzeit *deaktiviert*.",
            'weekly_on' => "✅ Wochenzusammenfassung *aktiviert*.",
            'weekly_off' => "🔕 Wochenzusammenfassung *deaktiviert*.",
            'monthly_on' => "✅ Monatszusammenfassung *aktiviert*.",
            'monthly_off' => "🔕 Monatszusammenfassung *deaktiviert*.",
            'weekly_status_on' => "📊 Die Wochenzusammenfassung ist derzeit *aktiviert*.",
            'weekly_status_off' => "📊 Die Wochenzusammenfassung ist derzeit *deaktiviert*.",
            'monthly_status_on' => "📊 Die Monatszusammenfassung ist derzeit *aktiviert*.",
            'monthly_status_off' => "📊 Die Monatszusammenfassung ist derzeit *deaktiviert*.",
            'weekly_summary' => "📊 *Wochenzusammenfassung — {date}*",
            'monthly_summary' => "📊 *Monatszusammenfassung — {date}*",
            'btn_enable' => "✅ Aktivieren",
            'btn_disable' => "🔕 Deaktivieren",
            'notify_statuses_line' => "📌 Status: *{list}*",
            'notify_statuses_all' => "alle",
            'notify_statuses_hint' => "✅ = kommt an. Tippe auf einen Status, um ihn aus- oder einzuschalten. Der letzte lässt sich nicht ausschalten: Um nichts zu bekommen, deaktiviere die Benachrichtigungen.",
            'btn_all_statuses' => "Alle Status",
            'st_sale' => "Verkauf / Approve",
            'st_deposit' => "Einzahlung",
            'st_registration' => "Registrierung",
            'st_hold' => "Lead / Hold",
            'st_rejected' => "Abgelehnt",
            'st_trash' => "Trash",
            'daily_top' => "🏆 Top-Kampagnen:",
            'daily_top_creatives' => "🎬 Top-Kreatives:",
            'daily_worst_creatives' => "🧊 Schlechteste Kreatives:",
            'creative_burnout' => "🔥 Ausgebrannt: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Statistik heute / 7T / 30T",
            'cmd_campaigns' => "📋 Aktive Kampagnen",
            'cmd_campaign' => "🔍 Kampagnenstatistik nach ID",
            'cmd_top' => "🏆 Top 5 Kampagnen nach Umsatz",
            'cmd_conversions' => "🔔 Letzte Conversions",
            'cmd_notify' => "🔔 Conversion-Benachrichtigungen on|off",
            'cmd_daily' => "📊 Tägliche Zusammenfassung on|off",
            'cmd_sources' => "🌐 Status der Traffic-Quellen",
            'cmd_lang' => "🌐 Bot-Sprache ändern",
            'cmd_help' => "📖 Befehlshilfe",
            'kbd_hint' => "Befehl wählen",
            'menu_stats' => "📊 Statistik",
            'menu_top' => "🏆 Top",
            'menu_campaigns' => "📋 Kampagnen",
            'menu_conversions' => "🔔 Conversions",
            'menu_notify' => "🛎 Benachrichtigungen",
            'menu_daily' => "📅 Zusammenfassung",
            'menu_lang' => "🌐 Sprache",
            'menu_help' => "📖 Hilfe",
            'not_allowed' => "⛔ Dieser Chat ist nicht mit Orbitra verbunden. Öffnen Sie im Panel Benachrichtigungen → Telegram → „Chat verbinden“ und senden Sie dem Bot den Code: /start CODE",
            'allow_usage' => "Verwendung: /allow <chat_id>",
            'allow_ok' => "✅ Chat {chat_id} wurde zur erlaubten Liste hinzugefügt.",
        ],
        'ko' => [
            'welcome' => "🚀 *Orbitra v{version} 봇에 오신 것을 환영합니다!*\n\n캠페인 통계를 확인할 수 있도록 도와드리겠습니다.\n\n사용 가능한 명령:\n/stats — 오늘 통계\n/stats 7d — 최근 7일\n/campaigns — 진행 중인 캠페인\n/campaign ID — 캠페인 상세\n/top — 수익 상위 5개\n/conversions — 최근 전환\n/notify on|off — 알림\n/daily on|off — 일일 요약\n/weekly on|off — 주간 요약\n/monthly on|off — 월간 요약\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — 봇 언어\n/help — 도움말\n/allow ID — 채팅 허용",
            'help' => "📖 *사용 가능한 명령:*\n\n/stats — 오늘 통계\n/stats 1d|7d|30d — 기간별 통계\n/stats yesterday — 어제\n/campaigns — 캠페인 목록\n/campaign ID — 캠페인 상세\n/top — 수익 상위 5개 캠페인\n/conversions — 최근 전환 10건\n/notify on|off — 전환 알림\n/daily on|off — 일일 요약\n/weekly on|off — 주간 요약\n/monthly on|off — 월간 요약\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — 언어 변경\n/allow ID — 채팅 허용",
            'stats_title' => "📊 *통계: {period}*",
            'clicks' => "클릭",
            'unique_clicks' => "고유",
            'conversions' => "전환",
            'revenue' => "수익",
            'cost' => "비용",
            'profit' => "이익",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "이 기간의 데이터가 없습니다.",
            'today' => "오늘",
            'yesterday' => "어제",
            'last_7d' => "7일",
            'last_30d' => "30일",
            'campaigns_title' => "📋 *진행 중인 캠페인:*",
            'no_campaigns' => "진행 중인 캠페인이 없습니다.",
            'campaign_detail' => "📊 *캠페인: {name}*",
            'campaign_not_found' => "❌ 캠페인을 찾을 수 없습니다.",
            'top_title' => "🏆 *수익 상위 5개 캠페인 (오늘):*",
            'no_top' => "오늘 데이터가 없습니다.",
            'conversions_title' => "🔔 *최근 전환:*",
            'no_conversions' => "전환이 없습니다.",
            'notify_on' => "✅ 전환 알림이 *켜졌습니다*.",
            'notify_off' => "🔕 전환 알림이 *꺼졌습니다*.",
            'daily_on' => "✅ 일일 요약이 *켜졌습니다*.",
            'daily_off' => "🔕 일일 요약이 *꺼졌습니다*.",
            'lang_set' => "✅ 언어가 설정되었습니다: *한국어*",
            'unknown' => "❓ 알 수 없는 명령입니다. /help를 입력하세요",
            'not_allowed' => "⛔ 이 채팅은 Orbitra에 연결되어 있지 않습니다. 패널에서 알림 → Telegram → “채팅 연결”을 연 다음 봇에 코드를 보내 주세요: /start CODE",
            'allow_usage' => "사용법: /allow <chat_id>",
            'allow_ok' => "✅ 채팅 {chat_id}이(가) 허용 목록에 추가되었습니다.",
            'new_conversion' => "🔔 *새 전환!*\n\n📊 캠페인: *{campaign}*\n📌 상태: `{status}`\n💰 금액: *{payout} {currency}*\n🌍 국가: {country}\n🕐 시각: {time}",
            'unmatched_postback' => "⚠️ *클릭이 매칭되지 않은 포스트백*\n\n❗ 사유: {reason}\n🔑 SubID: `{subid}`\n📌 상태: `{status}`\n💰 금액: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 시각: {time}\n\n로그 → 수신 포스트백에서 확인하세요",
            'daily_summary' => "📊 *일일 요약 — {date}*",
            'status' => "상태",
            'payout' => "페이아웃",
            'campaign' => "캠페인",
            'country' => "국가",
            'sources_title' => "🌐 *트래픽 소스:*",
            'sources_empty' => "📭 URL이 있는 소스가 없습니다.\n\nOrbitra 패널에서 소스를 추가하세요.",
            'sources_checking' => "🔄 모든 소스를 확인하는 중...",
            'sources_summary' => "📊 합계: 정상 {ok}개, 오류 {errors}개",
            'lang_prompt' => "🌐 현재 언어: *{lang}*\n언어를 선택하세요:",
            'lang_invalid' => "❌ 알 수 없는 언어입니다: {arg}.\n사용 가능: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 전환 알림은 현재 *켜져 있습니다*.",
            'notify_status_off' => "🔔 전환 알림은 현재 *꺼져 있습니다*.",
            'daily_status_on' => "📊 일일 요약은 현재 *켜져 있습니다*.",
            'daily_status_off' => "📊 일일 요약은 현재 *꺼져 있습니다*.",
            'weekly_on' => "✅ 주간 요약이 *켜졌습니다*.",
            'weekly_off' => "🔕 주간 요약이 *꺼졌습니다*.",
            'monthly_on' => "✅ 월간 요약이 *켜졌습니다*.",
            'monthly_off' => "🔕 월간 요약이 *꺼졌습니다*.",
            'weekly_status_on' => "📊 주간 요약은 현재 *켜져 있습니다*.",
            'weekly_status_off' => "📊 주간 요약은 현재 *꺼져 있습니다*.",
            'monthly_status_on' => "📊 월간 요약은 현재 *켜져 있습니다*.",
            'monthly_status_off' => "📊 월간 요약은 현재 *꺼져 있습니다*.",
            'weekly_summary' => "📊 *주간 요약 — {date}*",
            'monthly_summary' => "📊 *월간 요약 — {date}*",
            'btn_enable' => "✅ 켜기",
            'btn_disable' => "🔕 끄기",
            'notify_statuses_line' => "📌 상태: *{list}*",
            'notify_statuses_all' => "전체",
            'notify_statuses_hint' => "✅ 표시된 상태를 받아요. 상태를 누르면 끄거나 켤 수 있어요. 마지막 하나는 끌 수 없으니, 아무것도 받지 않으려면 알림을 끄세요.",
            'btn_all_statuses' => "모든 상태",
            'st_sale' => "판매 / 승인",
            'st_deposit' => "입금",
            'st_registration' => "가입",
            'st_hold' => "리드 / 보류",
            'st_rejected' => "거절됨",
            'st_trash' => "휴지통",
            'daily_top' => "🏆 상위 캠페인:",
            'daily_top_creatives' => "🎬 상위 크리에이티브:",
            'daily_worst_creatives' => "🧊 하위 크리에이티브:",
            'creative_burnout' => "🔥 소진: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 오늘 / 7일 / 30일 통계",
            'cmd_campaigns' => "📋 진행 중인 캠페인",
            'cmd_campaign' => "🔍 ID로 캠페인 통계",
            'cmd_top' => "🏆 수익 상위 5개 캠페인",
            'cmd_conversions' => "🔔 최근 전환",
            'cmd_notify' => "🔔 전환 알림 켜기|끄기",
            'cmd_daily' => "📊 일일 요약 켜기|끄기",
            'cmd_sources' => "🌐 트래픽 소스 상태",
            'cmd_lang' => "🌐 봇 언어 변경",
            'cmd_help' => "📖 명령 도움말",
            'kbd_hint' => "명령을 선택하세요",
            'menu_stats' => "📊 통계",
            'menu_top' => "🏆 상위",
            'menu_campaigns' => "📋 캠페인",
            'menu_conversions' => "🔔 전환",
            'menu_notify' => "🛎 알림",
            'menu_daily' => "📅 일일",
            'menu_lang' => "🌐 언어",
            'menu_help' => "📖 도움말"
        ],
        'vi' => [
            'welcome' => "🚀 *Chào mừng bạn đến với bot Orbitra v{version}!*\n\nMình sẽ giúp bạn theo dõi thống kê chiến dịch.\n\nCác lệnh có thể dùng:\n/stats — Thống kê hôm nay\n/stats 7d — 7 ngày qua\n/campaigns — Chiến dịch đang chạy\n/campaign ID — Chi tiết chiến dịch\n/top — Top 5 theo doanh thu\n/conversions — Chuyển đổi gần đây\n/notify on|off — Thông báo\n/daily on|off — Báo cáo hằng ngày\n/weekly on|off — Báo cáo hằng tuần\n/monthly on|off — Báo cáo hằng tháng\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Ngôn ngữ bot\n/help — Trợ giúp\n/allow ID — Cấp quyền cho một chat",
            'help' => "📖 *Các lệnh có thể dùng:*\n\n/stats — Thống kê hôm nay\n/stats 1d|7d|30d — Theo khoảng thời gian\n/stats yesterday — Hôm qua\n/campaigns — Danh sách chiến dịch\n/campaign ID — Chi tiết chiến dịch\n/top — Top 5 chiến dịch\n/conversions — 10 chuyển đổi gần nhất\n/notify on|off — Thông báo chuyển đổi\n/daily on|off — Báo cáo tổng hợp hằng ngày\n/weekly on|off — Báo cáo hằng tuần\n/monthly on|off — Báo cáo hằng tháng\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Đổi ngôn ngữ\n/allow ID — Cấp quyền cho một chat",
            'stats_title' => "📊 *Thống kê: {period}*",
            'clicks' => "Click",
            'unique_clicks' => "Duy nhất",
            'conversions' => "Chuyển đổi",
            'revenue' => "Doanh thu",
            'cost' => "Chi phí",
            'profit' => "Lợi nhuận",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "Không có dữ liệu trong khoảng thời gian này.",
            'today' => "Hôm nay",
            'yesterday' => "Hôm qua",
            'last_7d' => "7 ngày",
            'last_30d' => "30 ngày",
            'campaigns_title' => "📋 *Chiến dịch đang chạy:*",
            'no_campaigns' => "Không có chiến dịch nào đang chạy.",
            'campaign_detail' => "📊 *Chiến dịch: {name}*",
            'campaign_not_found' => "❌ Không tìm thấy chiến dịch.",
            'top_title' => "🏆 *Top 5 chiến dịch theo doanh thu (hôm nay):*",
            'no_top' => "Hôm nay chưa có dữ liệu.",
            'conversions_title' => "🔔 *Chuyển đổi gần đây:*",
            'no_conversions' => "Chưa có chuyển đổi nào.",
            'notify_on' => "✅ Đã *bật* thông báo chuyển đổi.",
            'notify_off' => "🔕 Đã *tắt* thông báo chuyển đổi.",
            'daily_on' => "✅ Đã *bật* báo cáo hằng ngày.",
            'daily_off' => "🔕 Đã *tắt* báo cáo hằng ngày.",
            'lang_set' => "✅ Đã chọn ngôn ngữ: *Tiếng Việt*",
            'unknown' => "❓ Không có lệnh này. Gõ /help để xem danh sách lệnh",
            'not_allowed' => "⛔ Chat này chưa được kết nối với Orbitra. Trong bảng quản trị, mở Thông báo → Telegram → “Kết nối chat” rồi gửi mã cho bot: /start CODE",
            'allow_usage' => "Cách dùng: /allow <chat_id>",
            'allow_ok' => "✅ Đã thêm chat {chat_id} vào danh sách được phép.",
            'new_conversion' => "🔔 *Có chuyển đổi mới!*\n\n📊 Chiến dịch: *{campaign}*\n📌 Trạng thái: `{status}`\n💰 Số tiền: *{payout} {currency}*\n🌍 Quốc gia: {country}\n🕐 Thời gian: {time}",
            'unmatched_postback' => "⚠️ *Postback không khớp lượt nhấp*\n\n❗ Lý do: {reason}\n🔑 SubID: `{subid}`\n📌 Trạng thái: `{status}`\n💰 Số tiền: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Thời gian: {time}\n\nKiểm tra tại: Nhật ký → Postback đến",
            'daily_summary' => "📊 *Báo cáo ngày — {date}*",
            'status' => "Trạng thái",
            'payout' => "Payout",
            'campaign' => "Chiến dịch",
            'country' => "Quốc gia",
            'sources_title' => "🌐 *Nguồn traffic:*",
            'sources_empty' => "📭 Chưa có nguồn nào có URL.\n\nHãy thêm nguồn trong bảng quản trị Orbitra.",
            'sources_checking' => "🔄 Đang kiểm tra tất cả nguồn...",
            'sources_summary' => "📊 Tổng: {ok} hoạt động tốt, {errors} có lỗi",
            'lang_prompt' => "🌐 Ngôn ngữ hiện tại: *{lang}*\nChọn ngôn ngữ:",
            'lang_invalid' => "❌ Không có ngôn ngữ: {arg}.\nCó thể chọn: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Thông báo chuyển đổi đang *bật*.",
            'notify_status_off' => "🔔 Thông báo chuyển đổi đang *tắt*.",
            'daily_status_on' => "📊 Báo cáo hằng ngày đang *bật*.",
            'daily_status_off' => "📊 Báo cáo hằng ngày đang *tắt*.",
            'weekly_on' => "✅ Đã *bật* báo cáo hằng tuần.",
            'weekly_off' => "🔕 Đã *tắt* báo cáo hằng tuần.",
            'monthly_on' => "✅ Đã *bật* báo cáo hằng tháng.",
            'monthly_off' => "🔕 Đã *tắt* báo cáo hằng tháng.",
            'weekly_status_on' => "📊 Báo cáo hằng tuần đang *bật*.",
            'weekly_status_off' => "📊 Báo cáo hằng tuần đang *tắt*.",
            'monthly_status_on' => "📊 Báo cáo hằng tháng đang *bật*.",
            'monthly_status_off' => "📊 Báo cáo hằng tháng đang *tắt*.",
            'weekly_summary' => "📊 *Báo cáo tuần — {date}*",
            'monthly_summary' => "📊 *Báo cáo tháng — {date}*",
            'btn_enable' => "✅ Bật",
            'btn_disable' => "🔕 Tắt",
            'notify_statuses_line' => "📌 Trạng thái: *{list}*",
            'notify_statuses_all' => "tất cả",
            'notify_statuses_hint' => "✅ là sẽ nhận. Chạm vào trạng thái để tắt hoặc bật. Không thể tắt trạng thái cuối cùng: để không nhận gì, hãy tắt thông báo.",
            'btn_all_statuses' => "Mọi trạng thái",
            'st_sale' => "Bán hàng / duyệt",
            'st_deposit' => "Nạp tiền",
            'st_registration' => "Đăng ký",
            'st_hold' => "Lead / chờ duyệt",
            'st_rejected' => "Bị từ chối",
            'st_trash' => "Rác",
            'daily_top' => "🏆 Chiến dịch tốt nhất:",
            'daily_top_creatives' => "🎬 Creative tốt nhất:",
            'daily_worst_creatives' => "🧊 Creative kém nhất:",
            'creative_burnout' => "🔥 Bão hòa: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Thống kê hôm nay / 7 ngày / 30 ngày",
            'cmd_campaigns' => "📋 Chiến dịch đang chạy",
            'cmd_campaign' => "🔍 Thống kê chiến dịch theo ID",
            'cmd_top' => "🏆 Top 5 chiến dịch theo doanh thu",
            'cmd_conversions' => "🔔 Chuyển đổi gần đây",
            'cmd_notify' => "🔔 Bật/tắt thông báo chuyển đổi (on|off)",
            'cmd_daily' => "📊 Bật/tắt báo cáo hằng ngày (on|off)",
            'cmd_sources' => "🌐 Trạng thái nguồn traffic",
            'cmd_lang' => "🌐 Đổi ngôn ngữ bot",
            'cmd_help' => "📖 Trợ giúp về lệnh",
            'kbd_hint' => "Chọn một lệnh",
            'menu_stats' => "📊 Thống kê",
            'menu_top' => "🏆 Top",
            'menu_campaigns' => "📋 Chiến dịch",
            'menu_conversions' => "🔔 Chuyển đổi",
            'menu_notify' => "🛎 Thông báo",
            'menu_daily' => "📅 Hằng ngày",
            'menu_lang' => "🌐 Ngôn ngữ",
            'menu_help' => "📖 Trợ giúp",
        ],
        'pt' => [
            'welcome' => "🚀 *Bem-vindo ao bot do Orbitra v{version}!*\n\nVou ajudar você a acompanhar as estatísticas das suas campanhas.\n\nComandos disponíveis:\n/stats — Estatísticas de hoje\n/stats 7d — Últimos 7 dias\n/campaigns — Campanhas ativas\n/campaign ID — Detalhes da campanha\n/top — Top 5 por receita\n/conversions — Conversões recentes\n/notify on|off — Notificações\n/daily on|off — Resumo diário\n/weekly on|off — Resumo semanal\n/monthly on|off — Resumo mensal\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Idioma do bot\n/help — Ajuda\n/allow ID — Autorizar um chat",
            'help' => "📖 *Comandos disponíveis:*\n\n/stats — Estatísticas de hoje\n/stats 1d|7d|30d — Por período\n/stats yesterday — Ontem\n/campaigns — Lista de campanhas\n/campaign ID — Detalhes da campanha\n/top — Top 5 campanhas\n/conversions — Últimas 10 conversões\n/notify on|off — Notificações de conversão\n/daily on|off — Resumo diário\n/weekly on|off — Resumo semanal\n/monthly on|off — Resumo mensal\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Mudar o idioma\n/allow ID — Autorizar um chat",
            'stats_title' => "📊 *Estatísticas: {period}*",
            'clicks' => "Cliques",
            'unique_clicks' => "Únicos",
            'conversions' => "Conversões",
            'revenue' => "Receita",
            'cost' => "Custo",
            'profit' => "Lucro",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "Sem dados para este período.",
            'today' => "Hoje",
            'yesterday' => "Ontem",
            'last_7d' => "7 dias",
            'last_30d' => "30 dias",
            'campaigns_title' => "📋 *Campanhas ativas:*",
            'no_campaigns' => "Nenhuma campanha ativa.",
            'campaign_detail' => "📊 *Campanha: {name}*",
            'campaign_not_found' => "❌ Campanha não encontrada.",
            'top_title' => "🏆 *Top 5 campanhas por receita (hoje):*",
            'no_top' => "Sem dados para hoje.",
            'conversions_title' => "🔔 *Conversões recentes:*",
            'no_conversions' => "Nenhuma conversão.",
            'notify_on' => "✅ Notificações de conversão *ativadas*.",
            'notify_off' => "🔕 Notificações de conversão *desativadas*.",
            'daily_on' => "✅ Resumo diário *ativado*.",
            'daily_off' => "🔕 Resumo diário *desativado*.",
            'lang_set' => "✅ Idioma definido: *Português (Brasil)*",
            'unknown' => "❓ Comando desconhecido. Use /help",
            'not_allowed' => "⛔ Este chat não está conectado ao Orbitra. No painel, abra Notificações → Telegram → “Conectar um chat” e envie o código ao bot: /start CODE",
            'allow_usage' => "Uso: /allow <chat_id>",
            'allow_ok' => "✅ Chat {chat_id} adicionado à lista de permitidos.",
            'new_conversion' => "🔔 *Nova conversão!*\n\n📊 Campanha: *{campaign}*\n📌 Status: `{status}`\n💰 Valor: *{payout} {currency}*\n🌍 País: {country}\n🕐 Hora: {time}",
            'unmatched_postback' => "⚠️ *Postback sem correspondência*\n\n❗ Motivo: {reason}\n🔑 SubID: `{subid}`\n📌 Status: `{status}`\n💰 Valor: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Hora: {time}\n\nConfira o registro: Logs → Postbacks recebidos",
            'daily_summary' => "📊 *Resumo diário — {date}*",
            'status' => "Status",
            'payout' => "Payout",
            'campaign' => "Campanha",
            'country' => "País",
            'sources_title' => "🌐 *Fontes de tráfego:*",
            'sources_empty' => "📭 Nenhuma fonte com URL.\n\nAdicione fontes no painel do Orbitra.",
            'sources_checking' => "🔄 Verificando todas as fontes...",
            'sources_summary' => "📊 Total: {ok} OK, {errors} com erros",
            'lang_prompt' => "🌐 Idioma atual: *{lang}*\nEscolha um idioma:",
            'lang_invalid' => "❌ Idioma desconhecido: {arg}.\nDisponíveis: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 As notificações de conversão estão *ativadas*.",
            'notify_status_off' => "🔔 As notificações de conversão estão *desativadas*.",
            'daily_status_on' => "📊 O resumo diário está *ativado*.",
            'daily_status_off' => "📊 O resumo diário está *desativado*.",
            'weekly_on' => "✅ Resumo semanal *ativado*.",
            'weekly_off' => "🔕 Resumo semanal *desativado*.",
            'monthly_on' => "✅ Resumo mensal *ativado*.",
            'monthly_off' => "🔕 Resumo mensal *desativado*.",
            'weekly_status_on' => "📊 O resumo semanal está *ativado*.",
            'weekly_status_off' => "📊 O resumo semanal está *desativado*.",
            'monthly_status_on' => "📊 O resumo mensal está *ativado*.",
            'monthly_status_off' => "📊 O resumo mensal está *desativado*.",
            'weekly_summary' => "📊 *Resumo semanal — {date}*",
            'monthly_summary' => "📊 *Resumo mensal — {date}*",
            'btn_enable' => "✅ Ativar",
            'btn_disable' => "🔕 Desativar",
            'notify_statuses_line' => "📌 Status: *{list}*",
            'notify_statuses_all' => "todos",
            'notify_statuses_hint' => "✅ significa que chega. Toque em um status para desativar ou ativar. O último não pode ser desativado: para não receber nada, desative as notificações.",
            'btn_all_statuses' => "Todos os status",
            'st_sale' => "Venda / aprovação",
            'st_deposit' => "Depósito",
            'st_registration' => "Registro",
            'st_hold' => "Lead / hold",
            'st_rejected' => "Rejeitado",
            'st_trash' => "Lixo",
            'daily_top' => "🏆 Melhores campanhas:",
            'daily_top_creatives' => "🎬 Melhores criativos:",
            'daily_worst_creatives' => "🧊 Piores criativos:",
            'creative_burnout' => "🔥 Saturação: {name} — ROI {was}% → {now}%",
            'cmd_stats' => "📊 Estatísticas de hoje / 7d / 30d",
            'cmd_campaigns' => "📋 Campanhas ativas",
            'cmd_campaign' => "🔍 Estatísticas da campanha por ID",
            'cmd_top' => "🏆 Top 5 campanhas por receita",
            'cmd_conversions' => "🔔 Conversões recentes",
            'cmd_notify' => "🔔 Notificações de conversão on|off",
            'cmd_daily' => "📊 Resumo diário on|off",
            'cmd_sources' => "🌐 Status das fontes de tráfego",
            'cmd_lang' => "🌐 Mudar o idioma do bot",
            'cmd_help' => "📖 Ajuda sobre os comandos",
            'kbd_hint' => "Escolha um comando",
            'menu_stats' => "📊 Estatísticas",
            'menu_top' => "🏆 Top",
            'menu_campaigns' => "📋 Campanhas",
            'menu_conversions' => "🔔 Conversões",
            'menu_notify' => "🛎 Notificações",
            'menu_daily' => "📅 Resumo",
            'menu_lang' => "🌐 Idioma",
            'menu_help' => "📖 Ajuda",
        ],
        'tr' => [
            'welcome' => "🚀 *Orbitra v{version} botuna hoş geldiniz!*\n\nKampanya istatistiklerinizi takip etmenize yardımcı olacağım.\n\nKullanılabilir komutlar:\n/stats — Bugünün istatistikleri\n/stats 7d — Son 7 gün\n/campaigns — Aktif kampanyalar\n/campaign ID — Kampanya detayları\n/top — Gelire göre ilk 5\n/conversions — Son dönüşümler\n/notify on|off — Bildirimler\n/daily on|off — Günlük özet\n/weekly on|off — Haftalık özet\n/monthly on|off — Aylık özet\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Bot dili\n/help — Yardım\n/allow ID — Bir sohbete izin ver",
            'help' => "📖 *Kullanılabilir komutlar:*\n\n/stats — Bugünün istatistikleri\n/stats 1d|7d|30d — Döneme göre\n/stats yesterday — Dün\n/campaigns — Kampanya listesi\n/campaign ID — Kampanya detayları\n/top — İlk 5 kampanya\n/conversions — Son 10 dönüşüm\n/notify on|off — Dönüşüm bildirimleri\n/daily on|off — Günlük özet raporu\n/weekly on|off — Haftalık özet\n/monthly on|off — Aylık özet\n/lang en|ru|uk|es|zh|fr|de|ko|vi|pt|tr — Dili değiştir\n/allow ID — Bir sohbete izin ver",
            'stats_title' => "📊 *İstatistikler: {period}*",
            'clicks' => "Tıklamalar",
            'unique_clicks' => "Tekil",
            'conversions' => "Dönüşümler",
            'revenue' => "Gelir",
            'cost' => "Maliyet",
            'profit' => "Kâr",
            'roi' => "ROI",
            'cr' => "CR",
            'no_data' => "Bu dönem için veri yok.",
            'today' => "Bugün",
            'yesterday' => "Dün",
            'last_7d' => "7 gün",
            'last_30d' => "30 gün",
            'campaigns_title' => "📋 *Aktif kampanyalar:*",
            'no_campaigns' => "Aktif kampanya yok.",
            'campaign_detail' => "📊 *Kampanya: {name}*",
            'campaign_not_found' => "❌ Kampanya bulunamadı.",
            'top_title' => "🏆 *Gelire göre ilk 5 kampanya (bugün):*",
            'no_top' => "Bugün için veri yok.",
            'conversions_title' => "🔔 *Son dönüşümler:*",
            'no_conversions' => "Dönüşüm yok.",
            'notify_on' => "✅ Dönüşüm bildirimleri *açıldı*.",
            'notify_off' => "🔕 Dönüşüm bildirimleri *kapatıldı*.",
            'daily_on' => "✅ Günlük özet *açıldı*.",
            'daily_off' => "🔕 Günlük özet *kapatıldı*.",
            'lang_set' => "✅ Dil ayarlandı: *Türkçe*",
            'unknown' => "❓ Bilinmeyen komut. /help yazın",
            'not_allowed' => "⛔ Bu sohbet Orbitra'ya bağlı değil. Panelde Bildirimler → Telegram → “Sohbet bağla” bölümünü açın ve bota kodu gönderin: /start CODE",
            'allow_usage' => "Kullanım: /allow <chat_id>",
            'allow_ok' => "✅ {chat_id} sohbeti izin verilenler listesine eklendi.",
            'new_conversion' => "🔔 *Yeni dönüşüm!*\n\n📊 Kampanya: *{campaign}*\n📌 Durum: `{status}`\n💰 Tutar: *{payout} {currency}*\n🌍 Ülke: {country}\n🕐 Saat: {time}",
            'unmatched_postback' => "⚠️ *Eşleşmeyen postback*\n\n❗ Neden: {reason}\n🔑 SubID: `{subid}`\n📌 Durum: `{status}`\n💰 Tutar: *{payout} {currency}*\n🌐 IP: `{ip}`\n🕐 Saat: {time}\n\nGünlüğü kontrol edin: Loglar → Gelen Postback'ler",
            'daily_summary' => "📊 *Günlük özet — {date}*",
            'status' => "Durum",
            'payout' => "Payout",
            'campaign' => "Kampanya",
            'country' => "Ülke",
            'sources_title' => "🌐 *Trafik kaynakları:*",
            'sources_empty' => "📭 URL'si olan kaynak yok.\n\nKaynakları Orbitra panelinden ekleyin.",
            'sources_checking' => "🔄 Tüm kaynaklar kontrol ediliyor...",
            'sources_summary' => "📊 Toplam: {ok} sorunsuz, {errors} hatalı",
            'lang_prompt' => "🌐 Geçerli dil: *{lang}*\nBir dil seçin:",
            'lang_invalid' => "❌ Bilinmeyen dil: {arg}.\nKullanılabilir: ru, en, uk, es, zh, fr, de, ko, vi, pt, tr",
            'notify_status_on' => "🔔 Dönüşüm bildirimleri şu anda *açık*.",
            'notify_status_off' => "🔔 Dönüşüm bildirimleri şu anda *kapalı*.",
            'daily_status_on' => "📊 Günlük özet şu anda *açık*.",
            'daily_status_off' => "📊 Günlük özet şu anda *kapalı*.",
            'weekly_on' => "✅ Haftalık özet *açıldı*.",
            'weekly_off' => "🔕 Haftalık özet *kapatıldı*.",
            'monthly_on' => "✅ Aylık özet *açıldı*.",
            'monthly_off' => "🔕 Aylık özet *kapatıldı*.",
            'weekly_status_on' => "📊 Haftalık özet şu anda *açık*.",
            'weekly_status_off' => "📊 Haftalık özet şu anda *kapalı*.",
            'monthly_status_on' => "📊 Aylık özet şu anda *açık*.",
            'monthly_status_off' => "📊 Aylık özet şu anda *kapalı*.",
            'weekly_summary' => "📊 *Haftalık özet — {date}*",
            'monthly_summary' => "📊 *Aylık özet — {date}*",
            'btn_enable' => "✅ Aç",
            'btn_disable' => "🔕 Kapat",
            'notify_statuses_line' => "📌 Durumlar: *{list}*",
            'notify_statuses_all' => "tümü",
            'notify_statuses_hint' => "✅ bildirimin geleceğini gösterir. Açmak veya kapatmak için bir duruma dokunun. Sonuncusu kapatılamaz: hiçbir şey almamak için bildirimleri kapatın.",
            'btn_all_statuses' => "Tüm durumlar",
            'st_sale' => "Satış / onay",
            'st_deposit' => "Yatırım",
            'st_registration' => "Kayıt",
            'st_hold' => "Lead / hold",
            'st_rejected' => "Reddedildi",
            'st_trash' => "Çöp",
            'daily_top' => "🏆 En iyi kampanyalar:",
            'daily_top_creatives' => "🎬 En iyi kreatifler:",
            'daily_worst_creatives' => "🧊 En kötü kreatifler:",
            'creative_burnout' => "🔥 Yıpranma: {name} — ROI %{was} → %{now}",
            'cmd_stats' => "📊 Bugün / 7g / 30g istatistikleri",
            'cmd_campaigns' => "📋 Aktif kampanyalar",
            'cmd_campaign' => "🔍 ID'ye göre kampanya istatistikleri",
            'cmd_top' => "🏆 Gelire göre ilk 5 kampanya",
            'cmd_conversions' => "🔔 Son dönüşümler",
            'cmd_notify' => "🔔 Dönüşüm bildirimleri on|off",
            'cmd_daily' => "📊 Günlük özet on|off",
            'cmd_sources' => "🌐 Trafik kaynaklarının durumu",
            'cmd_lang' => "🌐 Bot dilini değiştir",
            'cmd_help' => "📖 Komut yardımı",
            'kbd_hint' => "Bir komut seçin",
            'menu_stats' => "📊 İstatistikler",
            'menu_top' => "🏆 İlk 5",
            'menu_campaigns' => "📋 Kampanyalar",
            'menu_conversions' => "🔔 Dönüşümler",
            'menu_notify' => "🛎 Bildirimler",
            'menu_daily' => "📅 Özet",
            'menu_lang' => "🌐 Dil",
            'menu_help' => "📖 Yardım",
        ],
    ];

    $text = $texts[$lang][$key] ?? $texts['en'][$key] ?? $key;
    $params['version'] = $version;
    foreach ($params as $k => $v) {
        $text = str_replace('{' . $k . '}', $v, $text);
    }
    return $text;
}

// Languages the bot speaks — same list as botText() below and the panel's
// locales. The names are the native endonyms: a language picker should read
// in the language it selects.
function orbitraTelegramLanguages(): array
{
    return [
        'ru' => 'Русский',
        'en' => 'English',
        'uk' => 'Українська',
        'es' => 'Español',
        'fr' => 'Français',
        'de' => 'Deutsch',
        'zh' => '中文',
        'ko' => '한국어',
        'vi' => 'Tiếng Việt',
        'pt' => 'Português (Brasil)',
        'tr' => 'Türkçe',
    ];
}

// The command catalogue, in menu order. descriptions come from botText(), so
// the Telegram quick-command menu localizes with the bot; 'menu' is the
// human label the pinned keyboard shows for the same command (only the eight
// commands that make sense as one-tap buttons are pinned — /campaign needs an
// ID argument and /checksources is a rare action, both stay typed).
function orbitraTelegramCommands(): array
{
    return [
        ['command' => 'stats', 'key' => 'cmd_stats', 'menu' => 'menu_stats'],
        ['command' => 'campaigns', 'key' => 'cmd_campaigns', 'menu' => 'menu_campaigns'],
        ['command' => 'campaign', 'key' => 'cmd_campaign'],
        ['command' => 'top', 'key' => 'cmd_top', 'menu' => 'menu_top'],
        ['command' => 'conversions', 'key' => 'cmd_conversions', 'menu' => 'menu_conversions'],
        ['command' => 'notify', 'key' => 'cmd_notify', 'menu' => 'menu_notify'],
        ['command' => 'daily', 'key' => 'cmd_daily', 'menu' => 'menu_daily'],
        ['command' => 'sources', 'key' => 'cmd_sources'],
        ['command' => 'lang', 'key' => 'cmd_lang', 'menu' => 'menu_lang'],
        ['command' => 'help', 'key' => 'cmd_help', 'menu' => 'menu_help'],
    ];
}

/**
 * setMyCommands payloads for the default menu and every language Telegram
 * matches on. Pure data — the two callers (registerCommands here, the panel's
 * save_telegram_settings in api.php) each push it through their own API
 * helper, so no second copy of the descriptions can drift.
 */
function orbitraTelegramCommandPayloads(): array
{
    $payloads = [];
    foreach (array_merge(['default'], array_keys(orbitraTelegramLanguages())) as $scope) {
        $lang = $scope === 'default' ? 'en' : $scope;
        $commands = [];
        foreach (orbitraTelegramCommands() as $c) {
            $commands[] = ['command' => $c['command'], 'description' => botText($lang, $c['key'])];
        }
        $payloads[$scope] = ['commands' => $commands];
        if ($scope !== 'default') {
            $payloads[$scope]['language_code'] = $scope;
        }
    }
    return $payloads;
}

/** Push the localized quick-command menu to Telegram. Best effort. */
function orbitraTelegramRegisterCommands(string $token): array
{
    $results = [];
    foreach (orbitraTelegramCommandPayloads() as $scope => $params) {
        $results[$scope] = orbitraTelegramApi($token, 'setMyCommands', $params);
    }
    // The menu button next to the input field is the one-tap entry point to
    // that command list; clients default to it, but an explicit set makes the
    // quick commands visible even where an operator's client drifted.
    $results['menu_button'] = orbitraTelegramApi($token, 'setChatMenuButton', [
        'menu_button' => ['type' => 'commands'],
    ]);
    return $results;
}

/**
 * Escape the four entity characters of Telegram's legacy Markdown outside of
 * entities. Campaign names are operator input: "Pockets_Final" must arrive as
 * text, not as an accidental italic run that eats the message's own markers.
 */
function orbitraTelegramEscape(string $text): string
{
    return str_replace(
        ['\\', '_', '*', '[', '`'],
        ['\\\\', '\\_', '\\*', '\\[', '\\`'],
        $text
    );
}

/** Re-register the command menu at most once a day (the poller calls this). */
function orbitraTelegramMaybeRegisterCommands(PDO $pdo, string $token): void
{
    $stmt = $pdo->query("SELECT value FROM settings WHERE key = 'telegram_commands_sent'");
    $lastSent = $stmt ? $stmt->fetchColumn() : false;
    if ($stmt) {
        $stmt->closeCursor();
    }
    if ($lastSent === date('Y-m-d')) {
        return;
    }
    orbitraTelegramRegisterCommands($token);
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_commands_sent', ?)")
        ->execute([date('Y-m-d')]);
}

/** Inline keyboard: one row of language buttons, callback lang:<code>. */
function orbitraLangKeyboard(): array
{
    $row = [];
    foreach (orbitraTelegramLanguages() as $code => $name) {
        $row[] = ['text' => $name, 'callback_data' => 'lang:' . $code];
    }
    // Two even rows of four read better than one long strip on a phone.
    return ['inline_keyboard' => array_chunk($row, 3)];
}

/**
 * The pinned keyboard at the bottom of the chat — the visual menu. Buttons
 * carry readable localized labels ("📊 Статистика"), not slash syntax, so
 * there is nothing to memorize; orbitraTelegramResolveCommand() maps a tap
 * back to the command it stands for. is_persistent parks it at the input
 * field, resize_keyboard collapses it to compact rows.
 */
function orbitraReplyKeyboard(string $lang): array
{
    $labels = [];
    foreach (orbitraTelegramCommands() as $c) {
        if (!empty($c['menu'])) {
            $labels[] = ['text' => botText($lang, $c['menu'])];
        }
    }
    // 4 rows of two reads as a menu; a 2x4 wall of eight is cramped on phones.
    return [
        'keyboard' => [
            array_slice($labels, 0, 2),
            array_slice($labels, 2, 2),
            array_slice($labels, 4, 2),
            array_slice($labels, 6, 2),
        ],
        'is_persistent' => true,
        'resize_keyboard' => true,
        'input_field_placeholder' => botText($lang, 'kbd_hint'),
    ];
}

/**
 * What did the operator actually ask for? Typed input arrives as "/stats" or
 * "/stats@my_bot"; a pinned-keyboard tap arrives as the button's readable
 * label ("📊 Статистика"), matched against the chat's current language.
 * Returns the canonical "/command", or '' when nothing matches.
 */
function orbitraTelegramResolveCommand(string $text, string $lang): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if ($text[0] === '/') {
        // Typed input: the command is the first word only — everything after
        // it is the argument ("/lang qq" must resolve to /lang, not to the
        // unknown "/lang qq").
        $head = explode(' ', $text, 2)[0];
        return strtolower(preg_replace('/@[^@\s]+$/', '', $head));
    }
    foreach (orbitraTelegramCommands() as $c) {
        if (isset($c['menu']) && $text === botText($lang, $c['menu'])) {
            return '/' . $c['command'];
        }
    }
    return '';
}

// Send message to Telegram
function sendTelegram($token, $chatId, $text, $parseMode = 'Markdown', ?array $replyMarkup = null)
{
    $data = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => $parseMode,
        'disable_web_page_preview' => true
    ];
    if ($replyMarkup !== null) {
        $data['reply_markup'] = $replyMarkup;
    }
    return orbitraTelegramApi($token, 'sendMessage', $data);
}

/**
 * Handle one Telegram update.
 *
 * Both entry points land here: the webhook below, and telegram_poll_cron.php,
 * which is how the bot works on an install that has no HTTPS for Telegram to
 * call back to. Keep every command in this one switch — a second copy in the
 * poller is how the two drift apart.
 *
 * Handles message updates and callback_query updates (the inline keyboards
 * for /start, /lang, /notify, /daily and /campaigns answer with those).
 *
 * Returns true when the update carried something this bot acts on.
 */
function orbitraTelegramProcessUpdate(PDO $pdo, string $botToken, array $update): bool
{
    if (isset($update['callback_query'])) {
        return orbitraTelegramProcessCallback($pdo, $botToken, $update['callback_query']);
    }

    if (!isset($update['message'])) {
        return false;
    }

    $message = $update['message'];
    if (!isset($message['chat']['id'])) {
        return false;
    }

    $chatId = (string)$message['chat']['id'];
    $text = trim($message['text'] ?? '');
    $username = $message['from']['username'] ?? '';
    $firstName = $message['from']['first_name'] ?? '';

    // Chat allowlist: decide admission BEFORE any registration. An unknown
    // chat must not be able to self-register through this handler (previously
    // even /lang registered it) or pull statistics — it only gets a refusal.
    // A chat is admitted by the one-time code the panel shows ("/start CODE",
    // also what the t.me/<bot>?start=CODE deep link sends) — never by being
    // first to find the bot.
    if (!orbitraTelegramChatAllowed($pdo, $chatId)
        && !orbitraTelegramRedeemLinkCode($pdo, $chatId, $text, $username, $firstName)) {
        sendTelegram($botToken, $chatId, botText(orbitraTelegramGuestLang($message['from'] ?? []), 'not_allowed'));
        return true;
    }

    // Register/update chat and read the language it picked.
    $lang = orbitraTelegramChatLang($pdo, $chatId, $username, $firstName);

    // Parse command: typed "/stats 7d" or a pinned-keyboard label tap
    // ("📊 Статистика" — the whole text is the label, no argument).
    $command = orbitraTelegramResolveCommand($text, $lang);
    $arg = '';
    if ($command !== '' && $text[0] === '/') {
        $parts = explode(' ', $text, 2);
        $arg = trim($parts[1] ?? '');
    }

    switch ($command) {
        case '/start':
            sendTelegram($botToken, $chatId, botText($lang, 'welcome'), 'Markdown', orbitraLangKeyboard());
            // Pin the visual menu right away: /start is all the setup a new
            // chat needs.
            sendTelegram($botToken, $chatId, botText($lang, 'help'), 'Markdown', orbitraReplyKeyboard($lang));
            break;

        case '/help':
            // Re-pins the menu if the operator removed it.
            sendTelegram($botToken, $chatId, botText($lang, 'help'), 'Markdown', orbitraReplyKeyboard($lang));
            break;

        case '/stats':
            handleStats($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/campaigns':
            handleCampaigns($pdo, $botToken, $chatId, $lang);
            break;

        case '/campaign':
            handleCampaignDetail($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/top':
            handleTop($pdo, $botToken, $chatId, $lang);
            break;

        case '/conversions':
            handleConversions($pdo, $botToken, $chatId, $lang);
            break;

        case '/notify':
            handleNotify($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/daily':
            handleDaily($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/weekly':
            handleWeekly($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/monthly':
            handleMonthly($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/lang':
            handleLang($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/allow':
            handleAllow($pdo, $botToken, $chatId, $lang, $arg);
            break;

        case '/sources':
            handleSources($pdo, $botToken, $chatId, $lang);
            break;

        case '/checksources':
            handleCheckSources($pdo, $botToken, $chatId, $lang);
            break;

        default:
            sendTelegram($botToken, $chatId, botText($lang, 'unknown'));
            break;
    }

    return true;
}

/**
 * A tap on one of the bot's inline buttons. Telegram keeps the message the
 * button was attached to, so every tap is a fresh conversation turn: answer
 * the query (stops the client's spinner) and act on the payload.
 */
function orbitraTelegramProcessCallback(PDO $pdo, string $botToken, array $cb): bool
{
    $chatId = (string)($cb['message']['chat']['id'] ?? '');
    $data = (string)($cb['data'] ?? '');
    if ($chatId === '' || $data === '') {
        return false;
    }

    // Same allowlist gate as orbitraTelegramProcessUpdate: an unknown chat
    // gets the refusal, never a registration and never the button's action.
    if (!orbitraTelegramChatAllowed($pdo, $chatId)) {
        orbitraTelegramApi($botToken, 'answerCallbackQuery', ['callback_query_id' => $cb['id'] ?? '']);
        sendTelegram($botToken, $chatId, botText(orbitraTelegramGuestLang($cb['from'] ?? []), 'not_allowed'));
        return true;
    }

    orbitraTelegramApi($botToken, 'answerCallbackQuery', ['callback_query_id' => $cb['id'] ?? '']);

    $from = $cb['from'] ?? [];
    $lang = orbitraTelegramChatLang($pdo, $chatId, $from['username'] ?? '', $from['first_name'] ?? '');

    if (str_starts_with($data, 'lang:')) {
        $newLang = substr($data, 5);
        if (isset(orbitraTelegramLanguages()[$newLang])) {
            $pdo->prepare("UPDATE telegram_bot_chats SET language = ? WHERE chat_id = ?")->execute([$newLang, $chatId]);
            // The new keyboard replaces the pinned one, so the menu re-labels
            // in the chosen language on the same tap.
            sendTelegram($botToken, $chatId, botText($newLang, 'lang_set'), 'Markdown', orbitraReplyKeyboard($newLang));
        }
        return true;
    }

    if (str_starts_with($data, 'camp:')) {
        handleCampaignDetail($pdo, $botToken, $chatId, $lang, substr($data, 5));
        return true;
    }

    // /notify's status buttons: flip one status (or clear the filter) and
    // redraw the same message, so the ✅ marks follow the tap.
    if (str_starts_with($data, 'nst:')) {
        require_once __DIR__ . '/core/TelegramNotifyRules.php';
        $stKey = substr($data, 4);
        $current = orbitraChatNotifyStatuses($pdo, $chatId);
        if ($stKey === 'all') {
            $next = [];
        } elseif (in_array($stKey, TelegramNotifyRules::botStatusKeys(), true)) {
            $next = TelegramNotifyRules::toggleBotStatus($current, $stKey);
        } else {
            return true;
        }
        $next = TelegramNotifyRules::normalizeBotStatuses($next);
        try {
            $pdo->prepare("UPDATE telegram_bot_chats SET notify_statuses = ? WHERE chat_id = ?")
                ->execute([implode(',', $next), $chatId]);
        } catch (\Throwable $e) {
            return true; // pre-migration database
        }
        $stmt = $pdo->prepare("SELECT notify_conversions FROM telegram_bot_chats WHERE chat_id = ?");
        $stmt->execute([$chatId]);
        $enabled = (int) (bool) $stmt->fetchColumn();
        [$msg, $keyboard] = orbitraNotifyStatusView(
            $pdo, $chatId, $lang,
            botText($lang, $enabled ? 'notify_status_on' : 'notify_status_off'),
            [[['text' => botText($lang, $enabled ? 'btn_disable' : 'btn_enable'), 'callback_data' => 'notify']]]
        );
        $messageId = (int) ($cb['message']['message_id'] ?? 0);
        if ($messageId > 0) {
            orbitraTelegramApi($botToken, 'editMessageText', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => $msg,
                'parse_mode' => 'Markdown',
                'disable_web_page_preview' => true,
                'reply_markup' => ['inline_keyboard' => $keyboard],
            ]);
        } else {
            sendTelegram($botToken, $chatId, $msg, 'Markdown', ['inline_keyboard' => $keyboard]);
        }
        return true;
    }

    if (in_array($data, ['notify', 'daily', 'weekly', 'monthly'], true)) {
        $column = $data === 'notify' ? 'notify_conversions' : 'notify_' . $data;
        $key = $data === 'notify' ? 'notify_on' : $data . '_on';
        $keyOff = $data === 'notify' ? 'notify_off' : $data . '_off';
        // Toggle from the button's own current state.
        $stmt = $pdo->prepare("SELECT {$column} FROM telegram_bot_chats WHERE chat_id = ?");
        $stmt->execute([$chatId]);
        $enabled = ((int)$stmt->fetchColumn()) ? 0 : 1;
        $pdo->prepare("UPDATE telegram_bot_chats SET {$column} = ? WHERE chat_id = ?")->execute([$enabled, $chatId]);
        sendTelegram($botToken, $chatId, botText($lang, $enabled ? $key : $keyOff));
        return true;
    }

    return true;
}

/** Register/refresh a chat and return the language it will be spoken to in. */
function orbitraTelegramChatLang(PDO $pdo, string $chatId, string $username, string $firstName): string
{
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO telegram_bot_chats (chat_id, username, first_name) VALUES (?, ?, ?)");
    $stmt->execute([$chatId, $username, $firstName]);
    $pdo->prepare("UPDATE telegram_bot_chats SET username = ?, first_name = ?, is_active = 1 WHERE chat_id = ?")->execute([$username, $firstName, $chatId]);

    $stmt = $pdo->prepare("SELECT language FROM telegram_bot_chats WHERE chat_id = ?");
    $stmt->execute([$chatId]);
    $lang = $stmt->fetchColumn() ?: 'ru';
    return isset(orbitraTelegramLanguages()[$lang]) ? $lang : 'ru';
}

/**
 * One-time (per process) chat-policy migration. The bot used to be open to
 * every Telegram user; the allowlist must not lock existing operators out on
 * upgrade. So when a policy has never been recorded and chats already exist,
 * the install is marked 'grandfathered' — table membership is what admits a
 * chat, and every pre-existing chat is in the table. A fresh install (empty
 * table) records nothing yet: the first chat to message the bot registers as
 * the owner, and from the next update on, the table is non-empty and the
 * migration stamps it 'grandfathered' like any other existing install.
 */
function orbitraTelegramEnsureChatPolicy(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $policyRow = $pdo->query("SELECT value FROM settings WHERE key = 'telegram_chat_policy'")->fetchColumn();
        if ($policyRow !== false && (string) $policyRow !== '') {
            $done = true; // Policy already recorded — nothing to migrate.
            return;
        }
        $chatCount = (int) $pdo->query("SELECT COUNT(*) FROM telegram_bot_chats")->fetchColumn();
        if ($chatCount > 0) {
            $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('telegram_chat_policy', 'grandfathered')")->execute();
            $done = true;
        }
        // Table still empty: keep re-checking on later calls in this process.
        // A batch poller can register the first chat mid-run — the door must
        // close within the same run, not on the next one.
    } catch (\Throwable $e) {
        $done = true; // Don't retry a broken store on every update; fail open.
    }
}

/**
 * Whether a chat may interact with the bot. Admission is table membership:
 * chats registered before the allowlist existed are grandfathered, new ones
 * come in through a one-time link code from the panel
 * (orbitraTelegramRedeemLinkCode) or /allow from an admitted chat. Only an
 * explicit 'open' policy admits everyone. There is deliberately no "first
 * chat becomes the owner" rule any more: whoever finds the bot first is not
 * necessarily the operator.
 * Fails open on database trouble — a broken store must not strand the
 * operator's only monitoring channel.
 */
function orbitraTelegramChatAllowed(PDO $pdo, string $chatId): bool
{
    orbitraTelegramEnsureChatPolicy($pdo);
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM telegram_bot_chats WHERE chat_id = ? LIMIT 1");
        $stmt->execute([$chatId]);
        if ($stmt->fetchColumn()) {
            return true;
        }
        $policyRow = $pdo->query("SELECT value FROM settings WHERE key = 'telegram_chat_policy'")->fetchColumn();
        return is_string($policyRow) && $policyRow === 'open';
    } catch (\Throwable $e) {
        return true;
    }
}

/**
 * Admit a chat that sends the panel's one-time link code ("/start CODE").
 * The code lives in settings (telegram_link_code, 15 minutes, single use —
 * cleared on success) and is compared in constant time. On success the chat
 * row is created so the normal handler below treats it as registered.
 */
function orbitraTelegramRedeemLinkCode(PDO $pdo, string $chatId, string $text, string $username = '', string $firstName = ''): bool
{
    if (!preg_match('~^/start(?:@\w+)?\s+([A-Za-z0-9]{6,32})$~', trim($text), $m)) {
        return false;
    }
    try {
        $code = (string) $pdo->query("SELECT value FROM settings WHERE key = 'telegram_link_code'")->fetchColumn();
        $expires = (int) $pdo->query("SELECT value FROM settings WHERE key = 'telegram_link_code_expires'")->fetchColumn();
        if ($code === '' || $expires < time() || !hash_equals(strtoupper($code), strtoupper($m[1]))) {
            return false;
        }
        $pdo->prepare("DELETE FROM settings WHERE key IN ('telegram_link_code', 'telegram_link_code_expires')")->execute();
        $pdo->prepare("INSERT OR IGNORE INTO telegram_bot_chats (chat_id, username, first_name) VALUES (?, ?, ?)")
            ->execute([$chatId, $username, $firstName]);
        $pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES ('telegram_chat_policy', 'restricted')")->execute();
        return true;
    } catch (\Throwable $e) {
        error_log('Orbitra telegram link code failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Language for a chat the bot refuses: it is not registered, so there is no
 * stored preference — fall back to Telegram's own client language and, when
 * that says nothing usable, to the bot's default (ru), same as
 * orbitraTelegramChatLang().
 */
function orbitraTelegramGuestLang(array $from): string
{
    $code = strtolower(substr((string) ($from['language_code'] ?? ''), 0, 2));
    return isset(orbitraTelegramLanguages()[$code]) ? $code : 'ru';
}

/**
 * /allow <chat_id> — add a chat to the allowed list. Only reachable from an
 * already admitted chat (the admission gate in orbitraTelegramProcessUpdate
 * runs before the command switch), so the allowlist is grown by the operator,
 * never by the stranger asking.
 */
function handleAllow($pdo, $token, $chatId, $lang, $arg)
{
    $arg = trim($arg);
    if ($arg === '' || !preg_match('/^-?\d+$/', $arg)) {
        sendTelegram($token, $chatId, botText($lang, 'allow_usage'));
        return;
    }
    try {
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO telegram_bot_chats (chat_id, username, first_name) VALUES (?, '', '')");
        $stmt->execute([$arg]);
    } catch (\Throwable $e) {
        error_log('Orbitra telegram /allow failed: ' . $e->getMessage());
        sendTelegram($token, $chatId, botText($lang, 'allow_usage'));
        return;
    }
    sendTelegram($token, $chatId, botText($lang, 'allow_ok', ['chat_id' => $arg]));
}

/**
 * /lang — without an argument shows the current language and a one-tap
 * picker; a misspelled argument is an error, not a silent reset to Russian
 * (which is what the old default-branch did).
 */
function handleLang($pdo, $token, $chatId, $lang, $arg)
{
    $arg = strtolower(trim($arg));
    if ($arg === '') {
        $msg = botText($lang, 'lang_prompt', ['lang' => orbitraTelegramLanguages()[$lang]]);
        sendTelegram($token, $chatId, $msg, 'Markdown', orbitraLangKeyboard());
        return;
    }
    if (!isset(orbitraTelegramLanguages()[$arg])) {
        sendTelegram($token, $chatId, botText($lang, 'lang_invalid', ['arg' => $arg]));
        return;
    }
    $pdo->prepare("UPDATE telegram_bot_chats SET language = ? WHERE chat_id = ?")->execute([$arg, $chatId]);
    // lang_set doubles as the re-pin: the new keyboard replaces the old one,
    // so the menu labels and placeholder switch to the chosen language.
    sendTelegram($token, $chatId, botText($arg, 'lang_set'), 'Markdown', orbitraReplyKeyboard($arg));
}

/**
 * /notify and /daily share one shape: no argument answers with the current
 * state and a toggle button, on|off set it explicitly. The old handler read
 * a bare /notify as "off" — an easy way to unsubscribe by accident.
 */
function handleNotify($pdo, $token, $chatId, $lang, $arg)
{
    orbitraHandleToggle($pdo, $token, $chatId, $lang, $arg, 'notify_conversions', 'notify');
}

function handleDaily($pdo, $token, $chatId, $lang, $arg)
{
    orbitraHandleToggle($pdo, $token, $chatId, $lang, $arg, 'notify_daily', 'daily');
}

function handleWeekly($pdo, $token, $chatId, $lang, $arg)
{
    orbitraHandleToggle($pdo, $token, $chatId, $lang, $arg, 'notify_weekly', 'weekly');
}

function handleMonthly($pdo, $token, $chatId, $lang, $arg)
{
    orbitraHandleToggle($pdo, $token, $chatId, $lang, $arg, 'notify_monthly', 'monthly');
}

/** The chat's conversion-status filter ([] = every status). */
function orbitraChatNotifyStatuses($pdo, string $chatId): array
{
    require_once __DIR__ . '/core/TelegramNotifyRules.php';
    try {
        $stmt = $pdo->prepare("SELECT notify_statuses FROM telegram_bot_chats WHERE chat_id = ?");
        $stmt->execute([$chatId]);
        return TelegramNotifyRules::normalizeBotStatuses((string) $stmt->fetchColumn());
    } catch (\Throwable $e) {
        return []; // pre-migration database
    }
}

/**
 * /notify's status part: a "Statuses: ..." line under $msg and one button per
 * status (✅ when it arrives) plus "All statuses", appended to $keyboard. A tap
 * sends nst:<key> / nst:all, handled in orbitraTelegramProcessCallback.
 *
 * @return array{0: string, 1: array}
 */
function orbitraNotifyStatusView($pdo, string $chatId, string $lang, string $msg, array $keyboard): array
{
    require_once __DIR__ . '/core/TelegramNotifyRules.php';
    $selected = orbitraChatNotifyStatuses($pdo, $chatId);
    $labels = array_map(static fn($k) => botText($lang, 'st_' . $k), $selected);
    $msg .= "\n\n" . botText($lang, 'notify_statuses_line', [
        'list' => $labels ? implode(', ', $labels) : botText($lang, 'notify_statuses_all'),
    ]) . "\n" . botText($lang, 'notify_statuses_hint');

    $row = [];
    foreach (TelegramNotifyRules::botStatusKeys() as $key) {
        $row[] = [
            'text' => (!$selected || in_array($key, $selected, true) ? '✅ ' : '▫️ ') . botText($lang, 'st_' . $key),
            'callback_data' => 'nst:' . $key,
        ];
        if (count($row) === 2) {
            $keyboard[] = $row;
            $row = [];
        }
    }
    if ($row) {
        $keyboard[] = $row;
    }
    $keyboard[] = [['text' => ($selected ? '▫️ ' : '✅ ') . botText($lang, 'btn_all_statuses'), 'callback_data' => 'nst:all']];
    return [$msg, $keyboard];
}

function orbitraHandleToggle($pdo, $token, $chatId, $lang, $arg, string $column, string $name)
{
    // 'notify' predates the pattern; daily/weekly/monthly keys are just the
    // name with an _on/_off/_status suffix.
    if ($name === 'notify') {
        [$onKey, $offKey, $statusKey] = ['notify_on', 'notify_off', 'notify_status'];
    } else {
        [$onKey, $offKey, $statusKey] = [$name . '_on', $name . '_off', $name . '_status'];
    }

    $stmt = $pdo->prepare("SELECT {$column} FROM telegram_bot_chats WHERE chat_id = ?");
    $stmt->execute([$chatId]);
    $current = (int)((bool)$stmt->fetchColumn());

    $val = strtolower(trim($arg));
    if ($val === 'on' || $val === '1') {
        $new = 1;
    } elseif ($val === 'off' || $val === '0') {
        $new = 0;
    } else {
        // No or unknown argument: report the state, offer the toggle.
        $msg = botText($lang, $current ? $statusKey . '_on' : $statusKey . '_off');
        $btn = $current ? 'btn_disable' : 'btn_enable';
        $keyboard = [[['text' => botText($lang, $btn), 'callback_data' => $name]]];
        if ($name === 'notify') {
            // Conversion alerts also carry the chat's status filter.
            [$msg, $keyboard] = orbitraNotifyStatusView($pdo, $chatId, $lang, $msg, $keyboard);
        }
        sendTelegram($token, $chatId, $msg, 'Markdown', ['inline_keyboard' => $keyboard]);
        return;
    }

    $pdo->prepare("UPDATE telegram_bot_chats SET {$column} = ? WHERE chat_id = ?")->execute([$new, $chatId]);
    sendTelegram($token, $chatId, botText($lang, $new ? $onKey : $offKey));
}

// === Webhook entry point ===
// telegram_poll_cron.php requires this file for the handler above and defines
// ORBITRA_TELEGRAM_NO_WEBHOOK first, so the request-scoped code below stays out
// of the CLI path.
if (!defined('ORBITRA_TELEGRAM_NO_WEBHOOK') && PHP_SAPI !== 'cli') {
    $stmt = $pdo->query("SELECT value FROM settings WHERE key = 'telegram_bot_token'");
    $botToken = $stmt ? $stmt->fetchColumn() : '';
    if ($stmt) {
        $stmt->closeCursor();
    }

    if (!$botToken) {
        http_response_code(200);
        die('No token configured');
    }

    // Secret-token check. Telegram sends the secret back in
    // X-Telegram-Bot-Api-Secret-Token when setWebhook was called with a
    // secret_token — enforcement is conditional on the secret being stored in
    // settings, so installs provisioned without one keep working until the
    // panel generates it (the setWebhook call itself lives in api.php).
    $secretStmt = $pdo->query("SELECT value FROM settings WHERE key = 'telegram_webhook_secret'");
    $webhookSecret = $secretStmt ? (string) $secretStmt->fetchColumn() : '';
    if ($secretStmt) {
        $secretStmt->closeCursor();
    }
    // A polling install never registered a webhook, so nothing legitimate
    // posts here: anything that does is a forged update.
    $modeStmt = $pdo->query("SELECT value FROM settings WHERE key = 'telegram_mode'");
    $telegramMode = $modeStmt ? (string) $modeStmt->fetchColumn() : '';
    if ($modeStmt) {
        $modeStmt->closeCursor();
    }
    if ($telegramMode === 'polling') {
        http_response_code(403);
        exit;
    }
    // A webhook registered before secrets existed: re-register it with one
    // now and refuse this unsigned delivery — Telegram redelivers it, signed,
    // on its next attempt. If re-registration fails (Telegram unreachable),
    // keep serving as before rather than silence the operator's bot.
    if ($webhookSecret === '' && orbitraTelegramEnsureWebhookSecret($pdo, (string) $botToken)) {
        http_response_code(503);
        exit;
    }
    if ($webhookSecret !== '') {
        $receivedSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
        if (!hash_equals($webhookSecret, $receivedSecret)) {
            http_response_code(403);
            exit;
        }
    }

    $update = json_decode(file_get_contents('php://input'), true);
    if (is_array($update)) {
        orbitraTelegramProcessUpdate($pdo, $botToken, $update);
    }

    http_response_code(200);
    echo 'ok';
}

// === Command Handlers ===

/**
 * The start of "today" on the panel's clock (the first admin's profile
 * timezone, like the digests). clicks.created_at is stored in UTC, so a day
 * has to become an interval before SQL can compare with it. Counted on the
 * server's clock, "today" started at 03:00 for a Moscow panel on a UTC
 * server (#24).
 */
function orbitraTelegramToday(PDO $pdo, ?int $now = null): DateTimeImmutable
{
    $tz = new DateTimeZone(AdminPushNotify::panelTimezone($pdo));
    return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($tz)->setTime(0, 0, 0);
}

/** A moment on the panel's clock as the UTC string the stored times compare with. */
function orbitraTelegramUtcStamp(DateTimeImmutable $moment): string
{
    return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function handleStats($pdo, $token, $chatId, $lang, $period, ?int $now = null)
{
    $period = strtolower(trim($period));

    // Calendar days on the panel's clock, as a [from, to) interval in UTC.
    $today = orbitraTelegramToday($pdo, $now);
    switch ($period) {
        case 'yesterday':
            $from = orbitraTelegramUtcStamp($today->modify('-1 day'));
            $to = orbitraTelegramUtcStamp($today);
            $label = botText($lang, 'yesterday');
            break;
        case '7d':
            $from = orbitraTelegramUtcStamp($today->modify('-7 days'));
            $to = orbitraTelegramUtcStamp($today->modify('+1 day'));
            $label = botText($lang, 'last_7d');
            break;
        case '30d':
            $from = orbitraTelegramUtcStamp($today->modify('-30 days'));
            $to = orbitraTelegramUtcStamp($today->modify('+1 day'));
            $label = botText($lang, 'last_30d');
            break;
        default: // today
            $from = orbitraTelegramUtcStamp($today);
            $to = orbitraTelegramUtcStamp($today->modify('+1 day'));
            $label = botText($lang, 'today');
            break;
    }

    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as clicks,
            COUNT(DISTINCT ip) as unique_clicks,
            SUM(is_conversion) as conversions,
            SUM(revenue) as revenue,
            SUM(cost) as cost
        FROM clicks 
        WHERE created_at >= ? AND created_at < ?
    ");
    $stmt->execute([$from, $to]);
    $data = $stmt->fetch();

    if (!$data || $data['clicks'] == 0) {
        sendTelegram($token, $chatId, botText($lang, 'no_data'));
        return;
    }

    $clicks = (int)$data['clicks'];
    $unique = (int)$data['unique_clicks'];
    $conv = (int)$data['conversions'];
    $rev = CurrencyRates::amount((float)$data['revenue'], CurrencyRates::trackerCurrency($pdo));
    $costVal = CurrencyRates::amount((float)$data['cost'], CurrencyRates::trackerCurrency($pdo));
    $profit = CurrencyRates::amount((float)$data['revenue'] - (float)$data['cost'], CurrencyRates::trackerCurrency($pdo));
    $cr = $clicks > 0 ? number_format(($conv / $clicks) * 100, 2) : '0.00';
    $roi = (float)$data['cost'] > 0 ? number_format((((float)$data['revenue'] - (float)$data['cost']) / (float)$data['cost']) * 100, 1) : '∞';

    $sym = CurrencyRates::trackerSymbol($pdo);
    $msg = botText($lang, 'stats_title', ['period' => $label]) . "\n\n";
    $msg .= "👆 " . botText($lang, 'clicks') . ": *{$clicks}* ({$unique} " . botText($lang, 'unique_clicks') . ")\n";
    $msg .= "🎯 " . botText($lang, 'conversions') . ": *{$conv}*\n";
    $msg .= "💰 " . botText($lang, 'revenue') . ": *{$sym}{$rev}*\n";
    $msg .= "💸 " . botText($lang, 'cost') . ": *{$sym}{$costVal}*\n";
    $msg .= "📈 " . botText($lang, 'profit') . ": *{$sym}{$profit}*\n";
    $msg .= "📊 " . botText($lang, 'cr') . ": *{$cr}%* | " . botText($lang, 'roi') . ": *{$roi}%*";

    sendTelegram($token, $chatId, $msg);
}

function handleCampaigns($pdo, $token, $chatId, $lang, ?int $now = null)
{
    // Today on the panel's clock, as the UTC interval the stored times are
    // compared with.
    $today = orbitraTelegramToday($pdo, $now);
    $dayFrom = orbitraTelegramUtcStamp($today);
    $dayTo = orbitraTelegramUtcStamp($today->modify('+1 day'));
    $stmt = $pdo->query("
        SELECT c.id, c.name, c.alias,
            (SELECT COUNT(*) FROM clicks WHERE campaign_id = c.id AND created_at >= '{$dayFrom}' AND created_at < '{$dayTo}') as clicks,
            (SELECT SUM(revenue) FROM clicks WHERE campaign_id = c.id AND created_at >= '{$dayFrom}' AND created_at < '{$dayTo}') as revenue,
            (SELECT SUM(is_conversion) FROM clicks WHERE campaign_id = c.id AND created_at >= '{$dayFrom}' AND created_at < '{$dayTo}') as conv
        FROM campaigns c 
        WHERE c.is_archived = 0
        ORDER BY clicks DESC
        LIMIT 20
    ");
    $campaigns = $stmt->fetchAll();

    if (empty($campaigns)) {
        sendTelegram($token, $chatId, botText($lang, 'no_campaigns'));
        return;
    }

    $sym = CurrencyRates::trackerSymbol($pdo);
    $msg = botText($lang, 'campaigns_title') . "\n\n";
    foreach ($campaigns as $i => $c) {
        $clicks = (int)$c['clicks'];
        $rev = CurrencyRates::amount((float)($c['revenue'] ?? 0), CurrencyRates::trackerCurrency($pdo));
        $conv = (int)($c['conv'] ?? 0);
        $num = $i + 1;
        $msg .= "*{$num}.* `[{$c['id']}]` " . orbitraTelegramEscape($c['name']) . "\n";
        $msg .= "   👆 {$clicks} | 🎯 {$conv} | 💰 {$sym}{$rev}\n\n";
    }

    // The first ten campaigns become buttons: tapping one opens the detail
    // view without the operator retyping the ID. One button per row — two
    // columns of truncated campaign names read worse than a list.
    $keyboard = ['inline_keyboard' => []];
    foreach (array_slice($campaigns, 0, 10) as $c) {
        $label = "[{$c['id']}] " . mb_substr($c['name'], 0, 24);
        $keyboard['inline_keyboard'][] = [['text' => $label, 'callback_data' => 'camp:' . $c['id']]];
    }
    sendTelegram($token, $chatId, $msg, 'Markdown', $keyboard);
}

function handleCampaignDetail($pdo, $token, $chatId, $lang, $campaignId, ?int $now = null)
{
    $campaignId = (int)trim($campaignId);
    if (!$campaignId) {
        sendTelegram($token, $chatId, botText($lang, 'campaign_not_found'));
        return;
    }

    $stmt = $pdo->prepare("SELECT id, name, alias FROM campaigns WHERE id = ?");
    $stmt->execute([$campaignId]);
    $campaign = $stmt->fetch();

    if (!$campaign) {
        sendTelegram($token, $chatId, botText($lang, 'campaign_not_found'));
        return;
    }

    // Today on the panel's clock, as the UTC interval the stored times are
    // compared with.
    $today = orbitraTelegramToday($pdo, $now);
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as clicks,
            COUNT(DISTINCT ip) as unique_clicks,
            SUM(is_conversion) as conversions,
            SUM(revenue) as revenue,
            SUM(cost) as cost
        FROM clicks 
        WHERE campaign_id = ? AND created_at >= ? AND created_at < ?
    ");
    $stmt->execute([$campaignId, orbitraTelegramUtcStamp($today), orbitraTelegramUtcStamp($today->modify('+1 day'))]);
    $data = $stmt->fetch();

    $clicks = (int)$data['clicks'];
    $unique = (int)$data['unique_clicks'];
    $conv = (int)$data['conversions'];
    $rev = CurrencyRates::amount((float)$data['revenue'], CurrencyRates::trackerCurrency($pdo));
    $costVal = CurrencyRates::amount((float)$data['cost'], CurrencyRates::trackerCurrency($pdo));
    $profit = CurrencyRates::amount((float)$data['revenue'] - (float)$data['cost'], CurrencyRates::trackerCurrency($pdo));
    $cr = $clicks > 0 ? number_format(($conv / $clicks) * 100, 2) : '0.00';

    $sym = CurrencyRates::trackerSymbol($pdo);
    $msg = botText($lang, 'campaign_detail', ['name' => orbitraTelegramEscape($campaign['name'])]) . "\n";
    $msg .= "🔗 Alias: `{$campaign['alias']}`\n\n";
    $msg .= "👆 " . botText($lang, 'clicks') . ": *{$clicks}* ({$unique})\n";
    $msg .= "🎯 " . botText($lang, 'conversions') . ": *{$conv}*\n";
    $msg .= "💰 " . botText($lang, 'revenue') . ": *{$sym}{$rev}*\n";
    $msg .= "💸 " . botText($lang, 'cost') . ": *{$sym}{$costVal}*\n";
    $msg .= "📈 " . botText($lang, 'profit') . ": *{$sym}{$profit}*\n";
    $msg .= "📊 " . botText($lang, 'cr') . ": *{$cr}%*";

    sendTelegram($token, $chatId, $msg);
}

function handleTop($pdo, $token, $chatId, $lang, ?int $now = null)
{
    // Today on the panel's clock, as the UTC interval the stored times are
    // compared with.
    $today = orbitraTelegramToday($pdo, $now);
    $dayFrom = orbitraTelegramUtcStamp($today);
    $dayTo = orbitraTelegramUtcStamp($today->modify('+1 day'));
    $stmt = $pdo->query("
        SELECT c.id, c.name,
            COUNT(*) as clicks,
            SUM(cl.is_conversion) as conv,
            SUM(cl.revenue) as revenue
        FROM clicks cl
        JOIN campaigns c ON c.id = cl.campaign_id
        WHERE cl.created_at >= '{$dayFrom}' AND cl.created_at < '{$dayTo}'
        GROUP BY c.id
        ORDER BY revenue DESC
        LIMIT 5
    ");
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        sendTelegram($token, $chatId, botText($lang, 'no_top'));
        return;
    }

    $medals = ['🥇', '🥈', '🥉', '4️⃣', '5️⃣'];
    $sym = CurrencyRates::trackerSymbol($pdo);
    $msg = botText($lang, 'top_title') . "\n\n";
    foreach ($rows as $i => $r) {
        $rev = CurrencyRates::amount((float)$r['revenue'], CurrencyRates::trackerCurrency($pdo));
        $conv = (int)($r['conv'] ?? 0);
        $msg .= "{$medals[$i]} *" . orbitraTelegramEscape($r['name']) . "*\n";
        $msg .= "   💰 {$sym}{$rev} | 🎯 {$conv} | 👆 {$r['clicks']}\n\n";
    }

    sendTelegram($token, $chatId, $msg);
}

function handleConversions($pdo, $token, $chatId, $lang)
{
    $stmt = $pdo->query("
        SELECT cv.status, cv.payout, cv.currency, cv.created_at,
               c.name as campaign_name,
               cl.country
        FROM conversions cv
        LEFT JOIN clicks cl ON cl.id = cv.click_id
        LEFT JOIN campaigns c ON c.id = cl.campaign_id
        ORDER BY cv.created_at DESC
        LIMIT 10
    ");
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        sendTelegram($token, $chatId, botText($lang, 'no_conversions'));
        return;
    }

    $msg = botText($lang, 'conversions_title') . "\n\n";
    foreach ($rows as $r) {
        // Stored in UTC; shown on the panel's clock, like the panel's own log.
        $time = AdminPushNotify::panelClock($pdo, (string) $r['created_at'])->format('H:i');
        $payout = CurrencyRates::amount((float)$r['payout'], (string)($r['currency'] ?? ''));
        // Each conversion carries the currency its payout was stored in.
        $sym = CurrencyRates::symbol((string)($r['currency'] ?? ''));
        $flag = getCountryFlag($r['country'] ?? '');
        $msg .= "• `{$r['status']}` | {$sym}{$payout} | " . orbitraTelegramEscape((string)$r['campaign_name']) . " {$flag} {$time}\n";
    }

    sendTelegram($token, $chatId, $msg);
}

// Helper: country code to flag emoji
function getCountryFlag($code)
{
    if (strlen($code) !== 2)
        return '';
    $code = strtoupper($code);
    return mb_chr(0x1F1E6 + ord($code[0]) - ord('A')) . mb_chr(0x1F1E6 + ord($code[1]) - ord('A'));
}

// Handle /sources command - show traffic sources status
function handleSources($pdo, $token, $chatId, $lang)
{
    $stmt = $pdo->query("
        SELECT name, url, http_status, last_checked
        FROM traffic_sources
        WHERE is_archived = 0
        ORDER BY name ASC
    ");
    $sources = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Filter sources that have URL set
    $sources = array_filter($sources, function($s) {
        return !empty($s['url']);
    });

    if (empty($sources)) {
        $msg = botText($lang, 'sources_empty');
        sendTelegram($token, $chatId, $msg);
        return;
    }

    $msg = botText($lang, 'sources_title') . "\n\n";
    $okCount = 0;
    $errorCount = 0;

    foreach ($sources as $s) {
        $status = $s['http_status'] ?? 'unknown';
        $name = $s['name'];
        $url = $s['url'];

        if ($status === '200') {
            $icon = "✅";
            $okCount++;
        } elseif ($status === 'error' || $status === 'unknown') {
            $icon = "❌";
            $errorCount++;
        } elseif ($status === 'timeout') {
            $icon = "⏰";
            $errorCount++;
        } else {
            $icon = "⚠️";
            $errorCount++;
        }

        $msg .= $icon . " *" . $name . "*\n";
        $msg .= "   `" . $url . "` → `" . $status . "`\n";

        if ($s['last_checked']) {
            $time = AdminPushNotify::panelClock($pdo, (string) $s['last_checked'])->format('H:i');
            $msg .= "   _Проверено: " . $time . "_\n";
        }
        $msg .= "\n";
    }

    $summary = str_replace(['{ok}', '{errors}'], [$okCount, $errorCount], botText($lang, 'sources_summary'));
    $msg .= $summary;

    $msg .= "\n\n💡 /checksources — проверить все URLs";

    sendTelegram($token, $chatId, $msg);
}

// Handle /checksources command - check all traffic source URLs
function handleCheckSources($pdo, $token, $chatId, $lang)
{
    // Send initial message
    sendTelegram($token, $chatId, botText($lang, 'sources_checking'));

    // Get all sources with URLs
    $stmt = $pdo->query("
        SELECT id, url FROM traffic_sources
        WHERE url IS NOT NULL AND url != '' AND is_archived = 0
    ");
    $sources = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($sources)) {
        sendTelegram($token, $chatId, botText($lang, 'sources_empty'));
        return;
    }

    // Same guarded check as the panel button (core/url_guard.php).
    $checked = 0;
    $okCount = 0;

    foreach ($sources as $s) {
        $url = $s['url'];
        $result = checkUrlAvailability($url);

        $updateStmt = $pdo->prepare("UPDATE traffic_sources SET http_status = ?, last_checked = datetime('now'), status_message = ? WHERE id = ?");
        $updateStmt->execute([$result['status'], $result['message'], $s['id']]);

        $checked++;
        if ($result['status'] === '200') {
            $okCount++;
        }
    }

    // Send results
    handleSources($pdo, $token, $chatId, $lang);
}
