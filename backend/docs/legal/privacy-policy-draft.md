# WAFFRLI — Privacy policy DRAFT, version 2 (not published)

**Status (2026-12-24, phase 6):** draft. It describes what the backend, website and dashboard actually do,
checked against the code. It is **not legal advice, not a compliance statement and not published**.

Placeholders: `[TO CONFIRM: …]` in English, `[يُستكمل: …]` in Arabic. Nothing in brackets may be published.

## Before publishing

| # | Needed from | What |
|---|---|---|
| 1 | Project owner | Legal name, registration, address, contact for privacy requests |
| 2 | Project owner | Which one-time-code provider is enabled in production (the code supports LightOTP and Twilio); hosting provider and country |
| 3 | Project owner | How long financial records, rating comments, delivery photos, backups and driver records are kept |
| 4 | Project owner | Approval of the automatic removal and its delay (`docs/waffrli/personal-data-cleanup.md`), and what happens to a wallet balance of a closed account |
| 5 | Project owner | Minimum age, governing law and complaint authority, if the policy should name them |
| 6 | Flutter developer | `WAFFRLI_PRIVACY_DISCLOSURE.md`: exact data read by the apps, Android/iOS permissions, background location of the driver app, map provider, what Crashlytics and Performance Monitoring collect. **Not received yet; the sections marked "apps" must be reconciled with it** |
| 7 | Whoever is responsible for legal compliance | Review of the final text in both languages |

Then: dashboard → Content pages → Privacy policy → paste both languages → Publish. It appears at
`GET /api/v1/customer/content/privacy` and on the website at `/privacy-policy`. The page shows plain text:
use short lines instead of tables, as below.

## Facts behind the text

| Topic | What the system does |
|---|---|
| Phone verification | Six-digit code; the code is stored hashed, the phone and IP address as keyed hashes; rows are deleted a day after they expire |
| Sign-in | One active device per customer; a new sign-in ends the previous one. The website keeps a server session (7 days idle, 30 days at most) in a cookie the page's scripts cannot read, a security cookie, and the language and theme in the browser |
| Customer location | Only the pin of a saved address and its copy in the order. The backend has no customer tracking |
| Driver → customer data | During an active order: full name, phone, address, pin, notes, items, amount to collect. After the order: none of it |
| Customer → driver data | First name and vehicle type during an active order; never the driver's position |
| Driver location | Accepted only while available, on an order or on an open trip. Stored: last position, latest reading, meters per day and per order, trip start/end/stop points. No point-by-point track is stored |
| Notifications | Firebase Cloud Messaging receives the device token, a short text and identifiers (order number); no address, phone or amount |
| Maps | Website and dashboard load map images from OpenStreetMap servers. Road distances are computed on our own server (OSRM), nothing is sent out |
| Uploaded files | Profile photo: public link with an unguessable name. Delivery proof photo: private, staff with order access only |
| Staff access | Role-based permissions; important actions are logged with the staff member and IP address |
| Logs | Container logs rotate by size (5 × 10 MB per service). Error records: 30 days after they are resolved, 90 days at most without recurrence |
| Mobile monitoring | Crashlytics and Performance Monitoring are integrated, tested, and disabled in production until this policy is final. Google Analytics is not intentionally integrated |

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
We do not track your location. The app may use your device's location to place the map pin [TO CONFIRM: with the app disclosure].

**4. Orders and payments**
We store what you order, amounts, discounts, the payment method (wallet or cash), your notes, cancellations and refunds, the order's history, your wallet movements and your PLUS subscription.
You can rate an order and its driver and add a comment.

**5. Delivery**
The assigned driver sees your name, phone number, address, map point and notes only until your order is finished. You see the driver's first name and vehicle type. The driver may take a photo as proof of delivery; only authorized staff can open it.

**6. Drivers**
For drivers we store name, phone number, city, vehicle type and plate number, deliveries, trips, cash handled, earnings and ratings. Drivers sign in with their phone number and a password, which we store only in a protected (hashed) form.
While a driver is available, delivering or on a trip, the app sends their location. We keep the latest position, the distance of each day, order and trip, and the start, stop and end points of trips, to assign orders and calculate pay. We do not keep a point-by-point track, and customers never see the driver's location.
[TO CONFIRM: use of location while the app is in the background.] [TO CONFIRM: how long driver records are kept.]

**7. Notifications**
If you allow them, we send order updates and offers to your device. We store a device token, the device type and its name. You can turn notifications off in your device settings.

**8. Who processes data for us**
- One-time codes by SMS or WhatsApp: [TO CONFIRM: provider]. It receives your phone number and the code.
- Notifications: Google Firebase Cloud Messaging. It receives the device token and the notification.
- App stability: Google Firebase Crashlytics and Performance Monitoring [TO CONFIRM: enabled or not, and the data collected].
- Maps on the website: OpenStreetMap. Its servers receive your IP address and the map area you view. [TO CONFIRM: map provider in the apps.]
- Hosting: [TO CONFIRM: provider and country].
We give data to authorities when the law requires it. We do not sell personal data.

**9. Our staff**
Staff see only what their role allows, to run orders, support and accounts. Important actions are recorded.

**10. Support**
If you contact us, we use your phone number and order to help you. Calls, WhatsApp and e-mail are handled by those services under their own policies. [TO CONFIRM: how long support conversations are kept.]

**11. Technical logs**
Our servers record IP addresses, requests and errors for security and repair. They are deleted automatically as new ones arrive; error records are kept for at most 90 days after the last occurrence.

**12. Deleting your account**
You can delete your account in the app or at /delete-account on the website, after confirming a one-time code. This is not possible while an order is in progress.
Your account closes immediately and you are signed out everywhere. For 30 days you can restore it with your phone number and a new code. After that it cannot be restored.
We then remove your name, phone number, e-mail, photo, addresses, notes, notifications and device tokens [TO CONFIRM: within how many days]. This waits while a payment, a cancellation request or a wallet balance is still open. [TO CONFIRM: wallet balance of a closed account.]

**13. What we keep, and for how long**
- Your account data: while your account is active.
- Orders, payments, refunds and wallet movements: [TO CONFIRM: period and reason], without your identity once your data is removed.
- Rating comments and delivery photos: [TO CONFIRM].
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
لا نتتبّع موقعك. قد يستخدم التطبيق موقع جهازك لوضع الدبوس على الخريطة [يُستكمل: وفق وثيقة إفصاح التطبيق].

**4. الطلبات والمدفوعات**
نحفظ ما تطلبه والمبالغ والخصومات وطريقة الدفع (محفظة أو نقداً) وملاحظاتك وحالات الإلغاء والاسترداد وسجل الطلب وحركات محفظتك واشتراكك في PLUS.
يمكنك تقييم الطلب والسائق وإضافة تعليق.

**5. التوصيل**
يرى السائق المكلّف اسمك ورقم هاتفك وعنوانك ونقطة الخريطة وملاحظاتك إلى أن ينتهي طلبك فقط. وترى أنت اسم السائق الأول ونوع مركبته. قد يلتقط السائق صورة لإثبات التسليم، ولا يفتحها إلا الموظفون المخوّلون.

**6. السائقون**
نحفظ للسائق الاسم ورقم الهاتف والمدينة ونوع المركبة ورقم اللوحة والتوصيلات والرحلات والنقد المستلم والمستحقات والتقييمات. يسجّل السائق الدخول برقم هاتفه وكلمة مرور لا نحفظها إلا مشفّرة تشفيراً لا يمكن عكسه.
يرسل التطبيق موقع السائق ما دام متاحاً أو يوصل طلباً أو في رحلة. نحفظ آخر موقع، ومسافة كل يوم وطلب ورحلة، ونقاط بداية الرحلات وتوقفها ونهايتها، لإسناد الطلبات وحساب المستحقات. لا نحفظ مساراً نقطةً بنقطة، ولا يرى العملاء موقع السائق أبداً.
[يُستكمل: استخدام الموقع والتطبيق في الخلفية.] [يُستكمل: مدة حفظ سجلات السائقين.]

**7. الإشعارات**
إن سمحت بها نرسل إلى جهازك تحديثات الطلب والعروض. نحفظ رمز الجهاز ونوعه واسمه. يمكنك إيقاف الإشعارات من إعدادات جهازك.

**8. من يعالج البيانات لحسابنا**
- رموز التحقق عبر الرسائل أو واتساب: [يُستكمل: المزوّد]. يتلقى رقم هاتفك والرمز.
- الإشعارات: Google Firebase Cloud Messaging، وتتلقى رمز الجهاز ونص الإشعار.
- استقرار التطبيق: Google Firebase Crashlytics وPerformance Monitoring [يُستكمل: مفعّلة أم لا، والبيانات التي تجمعها].
- خرائط الموقع الإلكتروني: OpenStreetMap، وتتلقى خوادمها عنوان IP الخاص بك ومنطقة الخريطة التي تعرضها. [يُستكمل: مزوّد الخرائط في التطبيقات.]
- الاستضافة: [يُستكمل: المزوّد والبلد].
نقدّم البيانات إلى الجهات الرسمية عندما يفرض القانون ذلك. ولا نبيع البيانات الشخصية.

**9. موظفونا**
يرى الموظف ما يسمح به دوره فقط لإدارة الطلبات والدعم والحسابات، وتُسجَّل الإجراءات المهمة.

**10. الدعم**
عند تواصلك معنا نستخدم رقم هاتفك وطلبك لمساعدتك. تخضع المكالمات وواتساب والبريد لسياسات تلك الخدمات. [يُستكمل: مدة حفظ محادثات الدعم.]

**11. السجلات التقنية**
تسجّل خوادمنا عناوين IP والطلبات والأخطاء للأمان والإصلاح. تُحذف تلقائياً مع وصول سجلات جديدة، ولا تبقى سجلات الأخطاء أكثر من 90 يوماً بعد آخر تكرار.

**12. حذف الحساب**
يمكنك حذف حسابك من التطبيق أو من صفحة /delete-account في الموقع بعد التأكيد برمز لمرة واحدة. لا يمكن ذلك أثناء وجود طلب قيد التنفيذ.
يُغلق حسابك فوراً ويُسجَّل خروجك من كل الأجهزة. يمكنك استعادته خلال 30 يوماً برقم هاتفك ورمز جديد، وبعدها لا يمكن استعادته.
ثم نزيل اسمك ورقم هاتفك وبريدك وصورتك وعناوينك وملاحظاتك وإشعاراتك ورموز أجهزتك [يُستكمل: خلال كم يوماً]. وينتظر ذلك ما دام هناك دفعة أو طلب إلغاء أو رصيد محفظة غير مسوّى. [يُستكمل: مصير رصيد محفظة الحساب المغلق.]

**13. ما نحتفظ به ومدته**
- بيانات حسابك: ما دام الحساب فعّالاً.
- الطلبات والمدفوعات والمبالغ المستردة وحركات المحفظة: [يُستكمل: المدة والسبب]، ودون هويتك بعد إزالة بياناتك.
- تعليقات التقييم وصور التسليم: [يُستكمل].
- رقم هاتف محظور بسبب إساءة الاستخدام: ما دام الحظر قائماً.
- النسخ الاحتياطية: [يُستكمل: المدة]. قد تبقى فيها البيانات المزالة إلى أن تُستبدل.

**14. خياراتك**
يمكنك بنفسك تعديل ملفك وعناوينك وحذف صورتك وإيقاف الإشعارات وحذف حسابك. لطلب نسخة من بياناتك أو تصحيحها تواصل معنا: [يُستكمل: جهة التواصل].
[يُستكمل: الحقوق الأخرى وجهة الشكوى وفق القانون المطبّق.]

**15. التعديلات**
ننشر كل تعديل على هذه الصفحة برقم إصدار وتاريخ جديدين.
