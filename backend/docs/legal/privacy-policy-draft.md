# WAFFRLI — Privacy policy DRAFT, version 7 (not published)

**Status (2026-12-25, customer phase 7):** draft. It describes what the backend, website and dashboard actually do,
checked against the code, and what the two apps do according to the Flutter developer's
`WAFFRLI_PRIVACY_DISCLOSURE.md` of 2026-12-24 (answers: `privacy-disclosure-answers-ar.md`) and the findings of the
customer app's phase 7 audit. Version 4 corrects account deletion, device tokens, data kept on the phone and maps. Version 5 corrects signing out without a connection (disclosure update of 2026-12-25, section 2.9). Version 6 (disclosure update of 2026-12-26) corrects how long an unfinished order attempt stays on the phone (section 2.10) and adds late restaurant payments of drivers (section 3.7). Version 7 (later update of 2026-12-26) limits that attempt to 7 days from its first time (sections 2.5 and 2.10) and names the new cases of late payments (section 3.7). It is **not legal advice, not a compliance statement and not published**.

Placeholders: `[TO CONFIRM: …]` in English, `[يُستكمل: …]` in Arabic. Nothing in brackets may be published.

## Before publishing

| # | Needed from | What |
|---|---|---|
| 1 | Project owner | Legal name, registration, address, contact for privacy requests |
| 2 | Project owner | Nothing more to fill in, only a look at review. From the server on 2026-12-24: hosting at Hostinger in Germany (country from the server's network address), one-time codes through LightOTP (WhatsApp) |
| 3 | Project owner | How long financial records, rating comments, delivery photos, backups and driver records are kept |
| 4 | Project owner | Approval of the automatic removal and its delay (`docs/waffrli/personal-data-cleanup.md`), and what happens to a wallet balance of a closed account |
| 5 | Project owner | Minimum age, governing law and complaint authority, if the policy should name them |
| 6 | Project owner and Flutter developer | Whether the published app versions have Crashlytics and Performance Monitoring enabled. The text below describes them as enabled: publish it together with those versions, and update the Google Play Data safety form **before** the release. If they stay off, remove that paragraph |
| 7 | Flutter developer | Driver app: confirmed on 2026-12-25 that `TRACK_WHILE_AVAILABLE` is off in the current production configuration and the tested release builds. Still open: whether another build was distributed before (nothing known), and a check on a physical phone. Answered on 2026-12-26: it registers a device token even when notifications are refused, like the customer app |
| 8 | Flutter developer | Customer app: the map provider set in the published build (section 8 names OpenStreetMap) |
| 8a | Project owner and Flutter developer | An unfinished order attempt is deleted 7 days after it was first placed (owner's decision of 2026-12-26). Implemented in the customer app, commit `d8b3895`, but **not built or released yet**. The paragraph marked "7 days" in section 11 may only be published together with a customer app release that contains this commit; then remove the marker |
| 8b | Project owner | How long late restaurant payments of drivers and their review are kept on the server. There is no deletion time today |
| 9 | Project owner | The periods for unused sessions and push tokens are approved (2026-12-25, `docs/waffrli/stale-sessions.md`), but ending sessions is not switched on yet. Until then there is **no** limit for a session on the server: the bracketed sentences in sections 11 and 13 may only be published afterwards |
| 10 | Whoever is responsible for legal compliance | Review of the final text in both languages |

Then: dashboard → Content pages → Privacy policy → paste both languages → Publish. It appears at
`GET /api/v1/customer/content/privacy` and on the website at `/privacy-policy`. The page shows plain text:
use short lines instead of tables, as below.

## Facts behind the text

| Topic | What the system does |
|---|---|
| Phone verification | Six-digit code; the code is stored hashed, the phone and IP address as keyed hashes; rows are deleted a day after they expire |
| Sign-in | One active device per customer; a new sign-in ends the previous one. The website keeps a server session (7 days idle, 30 days at most) in a cookie the page's scripts cannot read, a security cookie, and the language and theme in the browser |
| Customer location | Stored: only the pin of a saved address and its copy in the order. The map screen of an address is the only place the app reads the phone's location (while in use, one reading at a time). Its map centre goes to `POST cities/detect` before the address is saved; the server compares it with the city circles and stores nothing |
| Store → customer data | In the store application: items, item notes and order notes with phone numbers removed. No name, phone, address, pin or amount |
| Driver → customer data | During an active order: full name, phone, address, pin, delivery notes, items with their notes, amounts. After the order: only city and area, items with their notes, and amounts |
| Customer → driver data | First name and vehicle type during an active order; never the driver's position |
| Driver location | The app records during an open trip or active order, also in the background with a permanent notification, about every 12 s; one reading when arriving at the office. The server accepts positions only while available, on an order or on an open trip. Stored: last position, latest reading, meters per day and per order, trip start/end/stop points. No point-by-point track is stored |
| Account deletion | Both ways use `DELETE me`: it needs a signed-in session, asks for no new code and is refused while an order is in progress. App: a confirmation. Website: a visitor who is not signed in first signs in with a one-time code; then a confirmation. Restoring within 30 days always needs a code |
| Kept on the customer's phone | The sign-in, encrypted. While the result of an order attempt is unknown: that attempt, encrypted, with the basket and address ids, total, notes, store name, account id and order key. Signing out deletes both at once (without a connection, see "Signing out without a connection"); so does deleting the account. When the **server** ends the session the attempt stays, unread, until somebody signs in (same account: the result is shown, then it is deleted; another account: deleted without being shown). From customer app commit `d8b3895` on, in every case at most 7 days from the first attempt by the phone's clock (sending again or restarting does not extend it), then deleted without being sent when the app is next opened or returned to, or at a sign-in. Nothing runs while the app is closed, so it stays until then. Older app versions have no limit. Not tested on a physical phone |
| Late restaurant payments (drivers) | When a driver paid a restaurant without a connection and the order then left them, or paid while the payment was on hold because another driver may have paid, the driver app keeps the order number, amount, currency, time, operation id, driver id and an optional note, encrypted, until our server has received them or the driver deletes them after a confirmation; no time limit, also after sign-out, and invisible to another driver on the same phone. The server keeps them as a financial record with the decision, the reviewer and both notes. The next driver of the order is told only that the restaurant may already have been paid, never by whom |
| Signing out without a connection | Both apps, according to the Flutter developer: the person is signed out on the phone at once, but our server does not know. The app keeps the old session token, the old installation number and the time, encrypted (Android Keystore, not in backups), and uses them only to repeat the sign-out: when the app is opened or returned to, at any sign-in, and every 30 s to 5 min while it is open. Deleted when the server confirms or answers that the session is gone (401); after 30 days, one last attempt at the next opening, then deleted. Nothing runs while the app is closed: until it is opened the session stays valid on the server and notifications of that account can still arrive. Not tested on a physical phone or iOS |
| Unused sessions on the server | A push token belongs to the session that registered it: once the session ends in any way, nothing is sent to it (tokens registered before this change have no such link until the app registers again). From the next deployment on, a session unused for 60 days (drivers and stores: 30) gets no notifications until the app is opened again. The session itself has no time limit yet; the limit is approved and not switched on |
| Notifications | Both apps register their device token even when the person refuses the permission to show notifications: messages are then still sent through Google, and the phone does not show them. Firebase Cloud Messaging receives the device token, a short text and identifiers (order number); no address, phone or amount. Marketing texts are written by staff. A device token is switched off at sign-out, at sign-in on another device and when Google reports it invalid; the row stays until the account's data is removed (deletion after a fixed time is built, switched off) |
| Maps | Website, dashboard and customer app load map images from OpenStreetMap servers (the customer app's provider is a build setting: if it changes, section 8 must change with it); the driver app from OpenFreeMap (behind Cloudflare). Google Maps opens only when the driver taps the button and receives the destination. Road distances are computed on our own server (OSRM), nothing is sent out |
| Uploaded files | Profile photo: public link with an unguessable name. Delivery proof photo: private, staff with order access only |
| Staff access | Role-based permissions; important actions are logged with the staff member and IP address |
| Logs | The web server writes the IP address, app or browser type and requested address. Request bodies are not written, so the point sent to `cities/detect` and driver positions sent to `POST location` are not in it; search words and the optional position of a driver's route request are part of the address and are. Container logs rotate by size (5 × 10 MB per service), not by age. Error records: 30 days after they are resolved, 90 days at most without recurrence |
| Driver app builds | Reported by the Flutter developer on 2026-12-25, not checked by us: `TRACK_WHILE_AVAILABLE` is off in the current production configuration and in the tested release APKs, so a driver who is available without an order or trip sends no position; about 12 s between positions during work; Crashlytics and Performance Monitoring off in configuration and manifest; no Google Analytics. Limits: GPS on a physical phone is not verified yet, and nothing is known about builds distributed earlier |
| Mobile monitoring | Crashlytics and Performance Monitoring are built in and disabled in production; the owner intends to enable them before release. No user id, name, phone, address, coordinates, amount or order number is attached by our code. Google Analytics and the advertising ID are not used |

---

## English

**WAFFRLI privacy policy**
Version [TO CONFIRM: number], effective [TO CONFIRM: date].

**1. Who we are**
WAFFRLI is a delivery service operated by [TO CONFIRM: legal name, registration, address].
For questions about your data: [TO CONFIRM: phone, WhatsApp or e-mail].
This policy covers the customer app, the driver app and the website.

**2. Creating a customer account and signing in**
You need a phone number. We send a one-time code to confirm it is yours; we do not use passwords.
We store your first and last name, phone number and language. E-mail and a profile photo are optional.
Only one device can be signed in at a time. The website uses only the cookies needed to keep you signed in and secure, and remembers your language and theme.

**3. Addresses and location**
You choose your delivery point on a map and may add an area, street and directions. We use them to deliver your orders and calculate the delivery fee.
The app reads your phone's location only on the map screen for an address, only if you allow it, one reading at a time and never in the background. If you refuse, you move the map by hand. We do not track you.
While you choose the point, the middle of the map is sent to our server to find your city, even before you save. If you allowed location, this can be where your phone is. We do not store it; we keep only the address you save.

**4. Orders and payments**
We store what you order, amounts, discounts, the payment method (wallet or cash), your notes, cancellations and refunds, the order's history, your wallet movements and your PLUS subscription.
You can rate an order and its driver and add a comment.

**5. Delivery**
The assigned driver sees your first and last name, phone number, address, map point and delivery notes only until your order is finished. Afterwards the driver's own record keeps the city and area, the items with their notes, and the amounts. You see the driver's first name and vehicle type. The driver may take a photo as proof of delivery; only authorized staff can open it.
A store that uses our store app sees the items and your notes, without phone numbers. It does not see your name, phone number or address.

**6. Drivers**
For drivers we store name, phone number, city, vehicle type and plate number, deliveries, trips, cash handled, earnings and ratings. Drivers sign in with their phone number and a password, which we store only in a protected (hashed) form.
While an order or trip is open, including the way back to the office, the driver app sends the driver's location about every 12 seconds. This continues when the screen is locked or another app is open, and a permanent notification shows it. It stops when the trip ends. We keep the latest position, the distance of each day, order and trip, and the start, stop and end points of trips, to assign orders and calculate pay. We do not keep a point-by-point track, and customers never see the driver's location.
If a driver pays a restaurant without an internet connection and the order is then cancelled, finished or given to another driver, or if another driver may already have paid for the same order, the driver app keeps this payment in encrypted form (order number, amount, time and an optional note) until our server has received it or the driver deletes it, also after signing out. Our staff review it and keep it with the decision as a financial record. Drivers should not write customer data in the note.
[TO CONFIRM: how long driver records, including these payments, are kept.]

**7. Notifications**
We send order updates and offers to your device. For this we store a device token, the device type and a random number created for the app installation. The customer app registers this token even if you do not allow notifications: they are then still sent through Google, but your phone does not show them. The token is switched off when you sign out; without an internet connection this happens later (section 11). The texts contain no phone number, address or amount. You can stop notifications from being shown in your device settings.

**8. Who processes data for us**
- One-time codes by WhatsApp: LightOTP. It receives your phone number and the code.
- Notifications: Google Firebase Cloud Messaging. It receives the device token, an installation number, the app version, the device type, your IP address and the notification.
- App stability: Google Firebase Crashlytics and Performance Monitoring. If the app crashes, or to measure its speed, they receive the technical error, installation numbers, device model, system version, memory use, network type, language, and the country derived from your IP address. We do not add your name, phone number, address, location or orders. Google keeps crash reports for 90 days. [TO CONFIRM: keep this paragraph only if both are enabled in the published versions.]
- Maps: OpenStreetMap on the website and in the customer app, OpenFreeMap (through Cloudflare) in the driver app. They receive your IP address, the app or browser used and the map area you view. If we change a map provider, we update this list. [TO CONFIRM: provider in the published customer app.]
- Google Maps: only when a driver chooses to open it; it receives the destination.
- Hosting: Hostinger, on a server in Germany.
We give data to authorities when the law requires it. We do not sell personal data, show advertising or use Google Analytics.

**9. Our staff**
Staff see only what their role allows, to run orders, support and accounts. Important actions are recorded.

**10. Support**
If you contact us, we use your phone number and order to help you. Calls, WhatsApp and e-mail are handled by those services under their own policies. [TO CONFIRM: how long support conversations are kept.]

**11. Technical logs**
Our servers record IP addresses, requested pages, including search words and the position in a driver's route request, and errors, for security and repair. They are deleted automatically as new ones arrive; error records are kept for at most 90 days after the last occurrence.

On your phone, the app keeps your sign-in in encrypted form and deletes it when you sign out.
If you sign out without an internet connection, you are signed out on the phone, but our server does not know yet. The app then keeps what it needs to finish signing out, encrypted and used only for that. It sends it when there is a connection and the app is open, and then deletes it. It keeps trying for 30 days; after that it makes one last attempt the next time the app is opened and deletes it in any case. Until the sign-out is complete, your session stays open on our server and notifications for your account may still reach the phone.
If the app is never opened again, our server cannot know that you signed out. Signing in to the customer app or website anywhere else ends the old session. If the app is not used for 60 days (drivers: 30 days), we stop sending notifications to it until it is opened again. [TO CONFIRM, only once the cleanup is switched on: Our server also ends a session that has not been used for 180 days (drivers: 90 days).]
If you place an order and the app does not learn whether it arrived, for example because the connection was lost, it keeps this attempt on your phone in encrypted form so that the order is not placed twice. It contains the numbers of your basket, account and saved address, the store's name, the total and your notes. It is deleted when the result is known. Signing out or deleting your account deletes it immediately.
[TO CONFIRM, 7 days: publish the next paragraph only together with a customer app release that contains commit d8b3895, then remove this line.]
If the result of your order is not known, this attempt is kept on your phone in encrypted form for up to 7 days from the time you placed it. The app deletes it the first time it is opened after that, even if nobody is signed in. If our server ended your session and you sign in with the same account during that time, we show you the result once it is known and then delete it. If another account signs in, we delete it without showing it.
Settings and downloaded pictures can stay until you remove the app.

**12. Deleting your account**
You can delete your account in the app or at /delete-account on the website. In the app you confirm the deletion; no new code is needed, because you are already signed in. On the website you first sign in with a one-time code, unless you are already signed in there, and then confirm. This is not possible while an order is in progress.
Your account closes immediately and you are signed out everywhere. For 30 days you can restore it with your phone number and a new code. After that it cannot be restored.
We then remove your name, phone number, e-mail, photo, addresses, notes, notifications and device tokens [TO CONFIRM: within how many days]. This waits while a payment, a cancellation request or a wallet balance is still open. [TO CONFIRM: wallet balance of a closed account.]

**13. What we keep, and for how long**
- Your account data: while your account is active.
- Orders, payments, refunds and wallet movements: [TO CONFIRM: period and reason], without your identity once your data is removed.
- Rating comments and delivery photos: [TO CONFIRM].
- Device tokens, also when you do not allow notifications: switched off when you sign out (without a connection: when the sign-out is completed), deleted with your account data. [TO CONFIRM, only once the cleanup is switched on: Tokens that were switched off are deleted after 90 days.]
- A phone number blocked for abuse: while the block is active.
- Backups: [TO CONFIRM: period]. They may still hold removed data until they are replaced.

**14. Your choices**
You can edit your profile and addresses, remove your photo, turn off notifications and delete your account yourself. To ask for a copy or a correction, contact us: [TO CONFIRM: contact].
[TO CONFIRM: other rights and complaint authority under the applicable law.]

**15. Changes**
We publish every change on this page with a new version number and date.

---

## العربية

**سياسة الخصوصية في وفّرلي**
الإصدار [يُستكمل: الرقم]، يسري من [يُستكمل: التاريخ].

**1. من نحن**
وفّرلي خدمة توصيل تديرها [يُستكمل: الاسم القانوني، السجل، العنوان].
للاستفسار عن بياناتك: [يُستكمل: هاتف أو واتساب أو بريد إلكتروني].
تشمل هذه السياسة تطبيق العملاء وتطبيق السائقين والموقع الإلكتروني.

**2. إنشاء حساب العميل وتسجيل الدخول**
تحتاج إلى رقم هاتف، ونرسل إليه رمزاً لمرة واحدة للتأكد من أنه لك، ولا نستخدم كلمات مرور.
نحفظ اسمك الأول والأخير ورقم هاتفك ولغتك. البريد الإلكتروني وصورة الملف اختياريان.
يمكن تسجيل الدخول من جهاز واحد فقط في الوقت نفسه. يستخدم الموقع ملفات الارتباط اللازمة فقط لإبقائك مسجّلاً وحماية جلستك، ويتذكر اللغة والمظهر.

**3. العناوين والموقع الجغرافي**
تختار نقطة التوصيل على الخريطة، ويمكنك إضافة المنطقة والشارع والإرشادات. نستخدمها لتوصيل طلباتك وحساب أجرة التوصيل.
يقرأ التطبيق موقع هاتفك في شاشة خريطة العنوان فقط، وبعد موافقتك، قراءة واحدة في كل مرة، ولا يقرؤه في الخلفية أبداً. إن رفضت تحرّك الخريطة بيدك. نحن لا نتتبّعك.
أثناء اختيار النقطة يُرسل منتصف الخريطة إلى خادمنا لمعرفة مدينتك، حتى قبل أن تحفظ العنوان. وإذا سمحت بالموقع فقد تكون هذه النقطة مكان هاتفك. لا نحفظها، ونحتفظ فقط بالعنوان الذي تحفظه.

**4. الطلبات والمدفوعات**
نحفظ ما تطلبه والمبالغ والخصومات وطريقة الدفع (محفظة أو نقداً) وملاحظاتك وحالات الإلغاء والاسترداد وسجل الطلب وحركات محفظتك واشتراكك في PLUS.
يمكنك تقييم الطلب والسائق وإضافة تعليق.

**5. التوصيل**
يرى السائق المكلّف اسمك الأول والأخير ورقم هاتفك وعنوانك ونقطة الخريطة وملاحظات التوصيل إلى أن ينتهي طلبك فقط. بعد ذلك يبقى في سجل السائق المدينة والمنطقة والأصناف مع ملاحظاتها والمبالغ. وترى أنت اسم السائق الأول ونوع مركبته. قد يلتقط السائق صورة لإثبات التسليم، ولا يفتحها إلا الموظفون المخوّلون.
المتجر الذي يستخدم تطبيق المتجر لدينا يرى الأصناف وملاحظاتك بعد إزالة أرقام الهواتف منها، ولا يرى اسمك ولا رقم هاتفك ولا عنوانك.

**6. السائقون**
نحفظ للسائق الاسم ورقم الهاتف والمدينة ونوع المركبة ورقم اللوحة والتوصيلات والرحلات والنقد المستلم والمستحقات والتقييمات. يسجّل السائق الدخول برقم هاتفه وكلمة مرور لا نحفظها إلا مشفّرة تشفيراً لا يمكن عكسه.
ما دام هناك طلب أو رحلة مفتوحة، ومنها طريق العودة إلى المكتب، يرسل تطبيق السائق موقعه كل 12 ثانية تقريباً. يستمر ذلك والشاشة مقفلة أو أثناء استخدام تطبيق آخر، ويظهر إشعار دائم يدل عليه، ويتوقف بانتهاء الرحلة. نحفظ آخر موقع، ومسافة كل يوم وطلب ورحلة، ونقاط بداية الرحلات وتوقفها ونهايتها، لإسناد الطلبات وحساب المستحقات. لا نحفظ مساراً نقطةً بنقطة، ولا يرى العملاء موقع السائق أبداً.
إذا دفع السائق للمطعم دون اتصال بالإنترنت، ثم أُلغي الطلب أو انتهى أو نُقل إلى سائق آخر، أو إذا كان سائق آخر ربما دفع عن الطلب نفسه، يحفظ تطبيق السائق هذه الدفعة مشفّرة (رقم الطلب والمبلغ والوقت وملاحظة اختيارية) حتى يستلمها خادمنا أو يحذفها السائق، ولو سجّل خروجه. يراجعها موظفونا، وتُحفظ مع القرار سجلاً مالياً. على السائق ألا يكتب بيانات العميل في الملاحظة.
[يُستكمل: مدة حفظ سجلات السائقين، ومنها هذه الدفعات.]

**7. الإشعارات**
نرسل إلى جهازك تحديثات الطلب والعروض. ولهذا نحفظ رمز الجهاز ونوعه ورقماً عشوائياً يُنشأ عند تثبيت التطبيق. يسجّل تطبيق العملاء هذا الرمز حتى إن لم تسمح بالإشعارات: تُرسل عندها عبر Google أيضاً لكن هاتفك لا يعرضها. يتوقف الرمز عند تسجيل خروجك، وإن خرجت دون اتصال بالإنترنت يتأخر ذلك (القسم 11). لا تحوي النصوص رقم هاتف ولا عنواناً ولا مبلغاً. يمكنك إيقاف ظهور الإشعارات من إعدادات جهازك.

**8. من يعالج البيانات لحسابنا**
- رموز التحقق عبر واتساب: LightOTP. يتلقى رقم هاتفك والرمز.
- الإشعارات: Google Firebase Cloud Messaging، وتتلقى رمز الجهاز ورقم التثبيت ونسخة التطبيق ونوع الجهاز وعنوان IP ونص الإشعار.
- استقرار التطبيق: Google Firebase Crashlytics وPerformance Monitoring. عند تعطل التطبيق أو لقياس سرعته تتلقيان الخطأ التقني وأرقام التثبيت وطراز الجهاز ونسخة النظام واستخدام الذاكرة ونوع الشبكة واللغة والبلد المستنتج من عنوان IP. لا نضيف اسمك ولا رقم هاتفك ولا عنوانك ولا موقعك ولا طلباتك. تحتفظ Google بتقارير الأعطال 90 يوماً. [يُستكمل: تبقى هذه الفقرة فقط إذا كانت الخدمتان مفعّلتين في النسخ المنشورة.]
- الخرائط: OpenStreetMap في الموقع الإلكتروني وتطبيق العميل، وOpenFreeMap (عبر Cloudflare) في تطبيق السائق. تتلقى عنوان IP الخاص بك ونوع التطبيق أو المتصفح ومنطقة الخريطة التي تعرضها. وإذا غيّرنا مزوّد خرائط نحدّث هذه القائمة. [يُستكمل: المزوّد في نسخة تطبيق العملاء المنشورة.]
- خرائط Google: فقط عندما يختار السائق فتحها، وتتلقى الوجهة.
- الاستضافة: Hostinger، على خادم في ألمانيا.
نقدّم البيانات إلى الجهات الرسمية عندما يفرض القانون ذلك. ولا نبيع البيانات الشخصية ولا نعرض إعلانات ولا نستخدم Google Analytics.

**9. موظفونا**
يرى الموظف ما يسمح به دوره فقط لإدارة الطلبات والدعم والحسابات، وتُسجَّل الإجراءات المهمة.

**10. الدعم**
عند تواصلك معنا نستخدم رقم هاتفك وطلبك لمساعدتك. تخضع المكالمات وواتساب والبريد لسياسات تلك الخدمات. [يُستكمل: مدة حفظ محادثات الدعم.]

**11. السجلات التقنية**
تسجّل خوادمنا للأمان والإصلاح عناوين IP والصفحات المطلوبة، ومنها كلمات البحث والموقع المرفق بطلب السائق للمسار، والأخطاء. تُحذف تلقائياً مع وصول سجلات جديدة، ولا تبقى سجلات الأخطاء أكثر من 90 يوماً بعد آخر تكرار.

على هاتفك يحفظ التطبيق بيانات دخولك مشفّرة ويحذفها عند تسجيل الخروج.
إن خرجت دون اتصال بالإنترنت، تخرج من التطبيق على الهاتف، لكن خادمنا لا يعلم بذلك بعد. يحفظ التطبيق عندها ما يلزم لإتمام الخروج مشفّراً، ويستخدمه لهذا الغرض فقط، ويرسله عند عودة الاتصال والتطبيق مفتوح، ثم يحذفه. تستمر المحاولة 30 يوماً، وبعدها يحاول مرة أخيرة عند فتح التطبيق ثم يحذفه في كل الأحوال. وحتى يكتمل الخروج تبقى جلستك مفتوحة على خادمنا، وقد تصل إلى الهاتف إشعارات حسابك.
وإذا لم يُفتح التطبيق بعدها أبداً، فلا يستطيع خادمنا أن يعرف أنك خرجت. دخولك إلى تطبيق العملاء أو الموقع من أي مكان آخر ينهي الجلسة القديمة. وإذا لم يُستخدم التطبيق 60 يوماً (للسائقين: 30 يوماً) نتوقف عن إرسال الإشعارات إليه حتى يُفتح من جديد. [يُستكمل، فقط بعد تفعيل التنظيف: وينهي خادمنا أيضاً الجلسة التي لم تُستخدم 180 يوماً (للسائقين: 90 يوماً).]
وإذا أرسلت طلباً ولم يعرف التطبيق إن كان قد وصل، بسبب انقطاع الاتصال مثلاً، يحفظ هذه المحاولة على هاتفك مشفّرة حتى لا يُرسل الطلب مرتين. تحوي المحاولة أرقام سلتك وحسابك وعنوانك المحفوظ واسم المتجر والمبلغ الإجمالي وملاحظاتك. تُحذف عند معرفة النتيجة. وتسجيل خروجك بنفسك أو حذف حسابك يحذفها فوراً.
[يُستكمل، 7 أيام: لا تُنشر الفقرة التالية إلا مع إصدار من تطبيق العميل يحوي الإيداع d8b3895، ثم يُحذف هذا السطر.]
إذا لم نعرف نتيجة طلبك، تبقى هذه المحاولة مشفّرة على هاتفك 7 أيام على الأكثر من وقتها، ثم يحذفها التطبيق عند أول فتح له بعدها، ولو لم تسجّل الدخول. إذا أنهى خادمنا جلستك ثم سجّلت الدخول بالحساب نفسه خلالها، نعرض لك النتيجة عند معرفتها ثم نحذفها. وإن سجّل حساب آخر نحذفها دون عرضها.
وقد تبقى الإعدادات والصور المحمّلة حتى تحذف التطبيق.

**12. حذف الحساب**
يمكنك حذف حسابك من التطبيق أو من صفحة /delete-account في الموقع. في التطبيق تؤكد الحذف دون رمز جديد لأنك مسجّل الدخول. وفي الموقع تسجّل الدخول أولاً برمز لمرة واحدة، إلا إذا كنت مسجّلاً فيه، ثم تؤكد الحذف. لا يمكن ذلك أثناء وجود طلب قيد التنفيذ.
يُغلق حسابك فوراً ويُسجَّل خروجك من كل الأجهزة. يمكنك استعادته خلال 30 يوماً برقم هاتفك ورمز جديد، وبعدها لا يمكن استعادته.
ثم نزيل اسمك ورقم هاتفك وبريدك وصورتك وعناوينك وملاحظاتك وإشعاراتك ورموز أجهزتك [يُستكمل: خلال كم يوماً]. وينتظر ذلك ما دام هناك دفعة أو طلب إلغاء أو رصيد محفظة غير مسوّى. [يُستكمل: مصير رصيد محفظة الحساب المغلق.]

**13. ما نحتفظ به ومدته**
- بيانات حسابك: ما دام الحساب فعّالاً.
- الطلبات والمدفوعات والمبالغ المستردة وحركات المحفظة: [يُستكمل: المدة والسبب]، ودون هويتك بعد إزالة بياناتك.
- تعليقات التقييم وصور التسليم: [يُستكمل].
- رموز الأجهزة، حتى إن لم تسمح بالإشعارات: تتوقف عند تسجيل الخروج (دون اتصال: عند اكتمال الخروج)، وتُحذف مع بيانات حسابك. [يُستكمل، فقط بعد تفعيل التنظيف: تُحذف الرموز المتوقفة بعد 90 يوماً.]
- رقم هاتف محظور بسبب إساءة الاستخدام: ما دام الحظر قائماً.
- النسخ الاحتياطية: [يُستكمل: المدة]. قد تبقى فيها البيانات المزالة إلى أن تُستبدل.

**14. خياراتك**
يمكنك بنفسك تعديل ملفك وعناوينك وحذف صورتك وإيقاف الإشعارات وحذف حسابك. لطلب نسخة من بياناتك أو تصحيحها تواصل معنا: [يُستكمل: جهة التواصل].
[يُستكمل: الحقوق الأخرى وجهة الشكوى وفق القانون المطبّق.]

**15. التعديلات**
ننشر كل تعديل على هذه الصفحة برقم إصدار وتاريخ جديدين.
