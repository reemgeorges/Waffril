# WAFFRLI — Privacy policy DRAFT (not published)

**Status:** draft prepared on 2026-12-24 from what the WAFFRLI backend, website and apps actually
store and send. It is **not legal advice and not published**. Before publishing it as the
`privacy` content page (Admin → Content pages → Privacy policy, Arabic and English, then
Publish), the owner must:

1. fill every `[TO CONFIRM …]` item (company identity, contact, providers actually enabled in
   production, retention periods);
2. confirm with the Flutter developer the mobile telemetry actually enabled (Firebase Crashlytics,
   Performance Monitoring, Analytics) and remove what is not used;
3. have the final text reviewed by whoever is responsible for legal compliance.

Once published it is served at `GET /api/v1/customer/content/privacy` and shown on the website at
`/privacy-policy` (the URL to give Google Play).

---

## English

**Who we are.** WAFFRLI is a delivery platform operated by [TO CONFIRM: legal name, registration,
address]. Contact: [TO CONFIRM: support phone / WhatsApp / email — the same contacts shown in the
app's support screen].

**What we collect and why**

| Data | Why |
|---|---|
| Phone number | To create your account and sign you in with a one-time code; to contact you about an order. |
| Name, optional e-mail, optional profile photo, language and currency preference | To run your account and show the app in your language. |
| Delivery addresses: label, area/street (optional), details, city and the map position you choose | To deliver your orders and calculate the delivery fee. The app may use your device location only to help you place the pin when you add an address [TO CONFIRM with the Flutter app]. |
| Orders: items, options, amounts, delivery fee, discounts, payment method (wallet or cash), status history, cancellation requests, refunds | To prepare, deliver and account for your orders, and for legal accounting records. |
| Wallet balance and wallet transactions | To show and use your wallet. |
| PLUS membership requests and cycles | To provide PLUS benefits. |
| Ratings of orders and drivers | To improve service quality. |
| Notifications and device push tokens (token, platform, device name/identifier) | To send order updates and, if you allow them, offers. |
| Technical logs (IP address, request errors) | Security, abuse prevention and fixing errors. |

We do **not** show your location to drivers other than the delivery address of an order they are
delivering, and customers never receive a driver's live location.

**Who receives data**

* The driver delivering your order sees your first name, phone number and the delivery address
  while the delivery is in progress.
* Service providers that process data for us: the SMS/WhatsApp one-time-code provider
  [TO CONFIRM: Twilio and/or LightOTP — whichever is enabled in production]; Google Firebase Cloud
  Messaging for push notifications; [TO CONFIRM: Firebase Crashlytics / Performance Monitoring if
  enabled in the mobile app]; our hosting provider [TO CONFIRM]. Map tiles on the website are
  loaded from OpenStreetMap servers, which receive your IP address.
* Authorities when the law requires it.

We do not sell personal data.

**Retention**

* Account data is kept while your account is active.
* Orders, payments, refunds and wallet records are kept for accounting [TO CONFIRM: period required
  by law].
* When you delete your account (below), it is deactivated immediately and can be recovered for
  30 days by signing in again with your phone number. After that period, personal data can be
  anonymized; financial records are kept without your identity. An account with a non-zero wallet
  balance, an open order or pending cash cannot be anonymized until that is settled.
  [TO CONFIRM: when anonymization is carried out after the 30 days.]

**Your choices and rights**

* Edit your profile and addresses in the app.
* Turn off notifications in your device settings.
* Delete your account in the app (Account → Delete account) or on the website at
  `/delete-account` (you confirm with a one-time code sent to your phone).
* Contact us to ask for a copy or correction of your data: [TO CONFIRM contact].

**Changes.** We will publish any update on this page with its new version and date.

---

## العربية

**من نحن.** وفرلي منصة توصيل تديرها [يُستكمل: الاسم القانوني، السجل، العنوان]. للتواصل:
[يُستكمل: هاتف/واتساب/بريد الدعم — نفس جهات الاتصال الظاهرة في شاشة الدعم].

**البيانات التي نجمعها ولماذا**

| البيانات | الغرض |
|---|---|
| رقم الهاتف | إنشاء الحساب وتسجيل الدخول برمز لمرة واحدة، والتواصل بشأن الطلب. |
| الاسم، البريد الإلكتروني (اختياري)، صورة الملف (اختيارية)، اللغة والعملة المفضلتان | إدارة حسابك وعرض التطبيق بلغتك. |
| عناوين التوصيل: الاسم، المنطقة والشارع (اختياري)، التفاصيل، المدينة، والموقع الذي تختاره على الخريطة | توصيل طلباتك وحساب أجرة التوصيل. قد يستخدم التطبيق موقع جهازك فقط لمساعدتك في تحديد الدبوس عند إضافة عنوان [يُؤكَّد مع تطبيق Flutter]. |
| الطلبات: المنتجات، الخيارات، المبالغ، أجرة التوصيل، الخصومات، طريقة الدفع (محفظة أو نقداً)، سجل الحالات، طلبات الإلغاء، المبالغ المستردة | تحضير طلباتك وتوصيلها ومحاسبتها، وللسجلات المحاسبية النظامية. |
| رصيد المحفظة وحركاتها | عرض المحفظة واستخدامها. |
| طلبات ودورات اشتراك PLUS | تقديم مزايا PLUS. |
| تقييمات الطلبات والسائقين | تحسين جودة الخدمة. |
| الإشعارات ورموز الإشعارات للجهاز (الرمز، المنصة، اسم/معرّف الجهاز) | إرسال تحديثات الطلب، والعروض إن سمحت بها. |
| سجلات تقنية (عنوان IP، أخطاء الطلبات) | الأمان ومنع إساءة الاستخدام وإصلاح الأخطاء. |

لا نُظهر موقعك للسائقين إلا عنوان التوصيل للطلب الذي يوصله، ولا يتلقى العملاء موقع السائق المباشر أبداً.

**من يتلقى البيانات**

* السائق الذي يوصل طلبك يرى اسمك الأول ورقم هاتفك وعنوان التوصيل أثناء التوصيل.
* مزودو خدمات يعالجون البيانات لحسابنا: مزود رموز الرسائل/واتساب [يُستكمل: Twilio و/أو LightOTP حسب
  المفعّل في الإنتاج]؛ Google Firebase Cloud Messaging للإشعارات؛ [يُستكمل: Firebase Crashlytics /
  Performance Monitoring إن كانت مفعّلة في التطبيق]؛ مزود الاستضافة [يُستكمل]. تُحمَّل خرائط الموقع من
  خوادم OpenStreetMap التي تتلقى عنوان IP الخاص بك.
* الجهات الرسمية عندما يفرض القانون ذلك.

لا نبيع البيانات الشخصية.

**مدة الاحتفاظ**

* تُحفظ بيانات الحساب ما دام الحساب فعّالاً.
* تُحفظ الطلبات والمدفوعات والمبالغ المستردة وسجلات المحفظة لأغراض المحاسبة [يُستكمل: المدة النظامية].
* عند حذف حسابك (أدناه) يُعطَّل فوراً ويمكن استعادته خلال 30 يوماً بتسجيل الدخول برقم هاتفك. بعد هذه
  المدة يمكن إخفاء هوية البيانات الشخصية مع الاحتفاظ بالسجلات المالية دون هويتك. لا يمكن إخفاء هوية حساب
  فيه رصيد محفظة غير صفري أو طلب مفتوح أو نقد معلّق حتى تتم تسويته. [يُستكمل: موعد إخفاء الهوية بعد الـ30 يوماً.]

**خياراتك وحقوقك**

* تعديل ملفك وعناوينك من التطبيق.
* إيقاف الإشعارات من إعدادات جهازك.
* حذف حسابك من التطبيق (الحساب ← حذف الحساب) أو من الموقع عبر `/delete-account` (تؤكد برمز يُرسل إلى هاتفك).
* التواصل معنا لطلب نسخة من بياناتك أو تصحيحها: [يُستكمل جهة الاتصال].

**التعديلات.** ننشر أي تحديث على هذه الصفحة مع رقم الإصدار والتاريخ.
