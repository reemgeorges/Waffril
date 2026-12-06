<?php

/**
 * WAFFRLI (2026-12-06) — AR/EN help content for the demo data.
 *
 * - FAQs: practical help about how the app works today. No contact detail
 *   is invented: contact questions point to the channels the app shows
 *   (set by the admins).
 * - Terms: one DRAFT page (the only content page the app has, key "terms")
 *   holding the terms of use, privacy, delivery, cancellation and refund
 *   and PLUS terms. It is created UNPUBLISHED and must be reviewed and
 *   approved (legal review) before launch.
 *
 * [question ar, question en, answer ar, answer en]
 */
return [
    'faqs' => [
        // About, contact
        ['ما هو وفّرلي؟', 'What is WAFFRLI?', 'وفّرلي تطبيق لطلب الطعام والبقالة والأدوية من المتاجر القريبة منك وتوصيلها إلى عنوانك.', 'WAFFRLI lets you order food, groceries and pharmacy items from nearby stores and have them delivered to your address.'],
        ['في أي المدن يعمل التطبيق؟', 'Which cities does the app serve?', 'يعرض التطبيق المدن ومناطق التوصيل المفعّلة حالياً عند اختيار العنوان.', 'The app shows the cities and delivery areas that are currently active when you choose your address.'],
        ['كيف أتواصل مع فريق الدعم؟', 'How do I contact support?', 'استخدم وسائل التواصل الظاهرة في التطبيق (صفحة الحساب). تُحدَّد هذه الوسائل من قبل الإدارة.', 'Use the contact options shown in the app (Account page). They are set by the WAFFRLI team.'],
        ['هل المنتجات والأسعار الحالية حقيقية؟', 'Are the current products and prices real?', 'خلال مرحلة التجربة تظهر منتجات تجريبية بأسعار توضيحية، مكتوب في وصفها أنها تجريبية، ولا يمكن طلبها من الحسابات الحقيقية.', 'During the trial period some products are demo products with illustrative prices; their description says so and they cannot be ordered from real accounts.'],
        // Account, login
        ['كيف أنشئ حساباً؟', 'How do I create an account?', 'أدخل رقم هاتفك، ثم رمز التحقق الذي يصلك، ثم أكمل اسمك.', 'Enter your phone number, then the verification code you receive, then complete your name.'],
        ['لم يصلني رمز التحقق، ماذا أفعل؟', 'I did not receive the verification code', 'انتظر انتهاء العداد ثم اطلب رمزاً جديداً، وتأكد من صحة الرقم. لا تشارك الرمز مع أي شخص.', 'Wait for the timer to end, then ask for a new code and check the number. Never share the code with anyone.'],
        ['كيف أغيّر لغة التطبيق؟', 'How do I change the language?', 'من صفحة الحساب ← الإعدادات اختر العربية أو الإنجليزية.', 'Go to Account → Settings and choose Arabic or English.'],
        ['كيف أحذف حسابي؟', 'How do I delete my account?', 'من صفحة الحساب اطلب حذف الحساب. يُنفّذ الطلب وفق سياسة الخصوصية بعد التحقق من عدم وجود طلبات قيد التنفيذ.', 'Request account deletion from the Account page. It is processed under the privacy policy once no order is in progress.'],
        // Ordering
        ['كيف أطلب؟', 'How do I place an order?', 'اختر متجراً، أضف المنتجات إلى السلة، اختر العنوان، ثم أكّد الطلب.', 'Choose a store, add products to the cart, pick your address and confirm the order.'],
        ['هل يمكنني الطلب من أكثر من متجر في نفس الطلب؟', 'Can I order from several stores at once?', 'كل طلب يكون من فرع واحد. اطلب من كل متجر طلباً مستقلاً.', 'Each order is from one branch. Place a separate order for each store.'],
        ['ما معنى "المتجر مغلق" أو "لا يستقبل طلبات"؟', 'What does "closed" or "not accepting orders" mean?', 'المتجر خارج ساعات عمله أو أوقف استقبال الطلبات مؤقتاً. يمكنك جدولة الطلب إن كان ذلك متاحاً.', 'The store is outside its opening hours or has paused orders. You can schedule the order when that option is available.'],
        ['هل يمكنني جدولة طلب لوقت لاحق؟', 'Can I schedule an order?', 'نعم، اختر وقت التسليم عند تأكيد الطلب ضمن الأوقات المتاحة.', 'Yes, pick a delivery time at checkout among the available slots.'],
        ['كيف أختار الحجم أو الإضافات؟', 'How do I choose sizes and add-ons?', 'افتح المنتج واختر الخيارات المطلوبة؛ يتغير السعر تلقائياً حسب اختيارك.', 'Open the product and choose its options; the price updates with your choice.'],
        ['لماذا تغيّر السعر عند التأكيد؟', 'Why did the price change at checkout?', 'إذا تغيّر سعر منتج أو رسم التوصيل بعد إضافته للسلة، يُطلب منك تأكيد السعر الجديد قبل إرسال الطلب.', 'If a price or the delivery fee changed after you added the item, you are asked to confirm the new amount before the order is sent.'],
        // Delivery
        ['كيف يُحسب رسم التوصيل؟', 'How is the delivery fee calculated?', 'حسب المسافة بين الفرع وعنوانك وفق شرائح تحددها الإدارة، ويظهر الرسم قبل التأكيد.', 'By the distance between the branch and your address, in bands set by the WAFFRLI team; it is shown before you confirm.'],
        ['كيف أتابع طلبي؟', 'How do I track my order?', 'من صفحة الطلبات تظهر حالة الطلب، وموقع السائق عند خروجه للتوصيل.', 'The Orders page shows the status, and the driver\'s position once the order is on its way.'],
        ['ماذا لو لم يجدني السائق؟', 'What if the driver cannot find me?', 'سيحاول السائق الاتصال بك. تأكد من دقة العنوان وتفاصيله (البناء، الطابق).', 'The driver will try to call you. Keep your address and its details (building, floor) accurate.'],
        ['هل أدفع نقداً عند الاستلام؟', 'Do I pay cash on delivery?', 'نعم، الدفع نقداً عند الاستلام، ويمكن استخدام رصيد المحفظة إن وُجد.', 'Yes, you pay cash on delivery; you can also use your wallet balance if you have one.'],
        // Cancellation, refund
        ['كيف ألغي طلبي؟', 'How do I cancel an order?', 'يمكنك الإلغاء مباشرة ما دام الطلب قيد الانتظار. بعد قبوله ترسل طلب إلغاء وتراجعه الإدارة.', 'You can cancel directly while the order is pending. Once accepted, you send a cancellation request that the team reviews.'],
        ['متى أسترد المبلغ؟', 'When do I get a refund?', 'عند الموافقة على الاسترداد يُضاف المبلغ إلى محفظتك في التطبيق أو يُعاد نقداً حسب الحالة. (نص مبدئي قيد المراجعة)', 'When a refund is approved the amount goes to your in-app wallet or is returned in cash, depending on the case. (Draft text under review)'],
        ['وصلني منتج ناقص أو تالف', 'An item was missing or damaged', 'أبلغنا من صفحة الطلب خلال يوم التسليم وسنراجع الحالة.', 'Report it from the order page on the day of delivery and the team will review it.'],
        // Ratings, wallet
        ['كيف أقيّم الطلب والسائق؟', 'How do I rate an order and the driver?', 'بعد التسليم يظهر زر التقييم في صفحة الطلب: تقييم للطلب وتقييم مستقل للسائق.', 'After delivery the order page lets you rate the order and, separately, the driver.'],
        ['ما هي المحفظة؟', 'What is the wallet?', 'رصيد داخل التطبيق يُضاف إليه المسترد من الطلبات ويمكن استخدامه في الطلبات القادمة.', 'An in-app balance that receives refunds and can be used for later orders.'],
        // PLUS
        ['ما هو وفّرلي بلس؟', 'What is WAFFRLI PLUS?', 'اشتراك يمنح توصيلات مجانية في كل دورة وخصومات لدى متاجر مختارة.', 'A membership with free deliveries in each cycle and discounts at selected stores.'],
        ['كيف أشترك في بلس؟', 'How do I join PLUS?', 'من صفحة بلس اختر الخطة وأرسل الطلب، ثم تتواصل معك الإدارة لتأكيد الاشتراك. لا يُفعّل أي اشتراك قبل تأكيد الإدارة.', 'Choose a plan on the PLUS page and send a request; the team contacts you to confirm. No membership starts before the team confirms it.'],
        ['ماذا يحدث عند انتهاء التوصيلات المجانية؟', 'What happens when my free deliveries run out?', 'تحصل على خصم على رسم التوصيل بالنسبة التي تحددها الإدارة حتى بداية الدورة التالية.', 'You get a discount on the delivery fee, at the rate set by the team, until your next cycle starts.'],
        ['هل يجتمع خصم بلس مع العروض العامة؟', 'Does the PLUS discount combine with offers?', 'لخصم بلس الأولوية على العروض العامة في المتجر نفسه، فيُطبَّق خصم بلس بدلاً من العرض.', 'The PLUS discount has priority over general offers at the same store: PLUS applies instead of the offer.'],
        ['كيف ألغي أو أجدد اشتراك بلس؟', 'How do I renew or cancel PLUS?', 'أرسل طلب تجديد أو إلغاء من صفحة بلس، وتراجعه الإدارة.', 'Send a renewal or cancellation request from the PLUS page; the team reviews it.'],
        // Drivers
        ['كيف يبدأ السائق العمل؟', 'How does a driver start work?', 'يسجّل السائق دخوله في تطبيق السائق ويجعل حالته "متاح" ليستقبل الطلبات.', 'The driver signs in to the driver app and switches to "available" to receive orders.'],
        ['كيف يسلّم السائق النقد؟', 'How do drivers hand in cash?', 'تُجمَع مبالغ الطلبات النقدية يومياً وتُسوّى مع الإدارة في تسوية يومية تظهر في لوحة التحكم.', 'Cash from orders is handed in daily and settled with the team in a daily settlement shown in the admin panel.'],
        ['ماذا يفعل السائق إذا رفض الزبون الطلب؟', 'What if a customer refuses the order?', 'يبلغ السائق الإدارة من التطبيق، وتُسجّل الإدارة الإلغاء وطريقة التعامل مع الطلب (إعادته إلى الفرع مثلاً).', 'The driver reports it in the app; the team records the cancellation and what happened to the order (for example returned to the branch).'],
        // Privacy
        ['ما البيانات التي يجمعها التطبيق؟', 'What data does the app collect?', 'رقم الهاتف والاسم والعناوين والطلبات، لتنفيذ الطلبات فقط. التفاصيل في سياسة الخصوصية. (نص مبدئي قيد المراجعة)', 'Your phone number, name, addresses and orders, to deliver your orders. Details are in the privacy policy. (Draft text under review)'],
    ],

    'terms' => [
        'title' => ['ar' => 'مسودة — الشروط والأحكام (تحتاج إلى اعتماد قبل الإطلاق)', 'en' => 'DRAFT — Terms and conditions (to be approved before launch)'],
        'body' => [
            'ar' => <<<'TXT'
مسودة للمراجعة القانونية — غير منشورة. هذا النص مبدئي ويحتاج إلى مراجعة واعتماد قبل الإطلاق، ولا يُعد نصاً نهائياً.

١. شروط الاستخدام
يتيح وفّرلي طلب المنتجات من المتاجر المشاركة وتوصيلها. باستخدامك التطبيق توافق على تقديم معلومات صحيحة (الاسم، الهاتف، العنوان) وعلى استخدامه لأغراض مشروعة.

٢. الخصوصية
نجمع رقم الهاتف والاسم والعناوين وسجل الطلبات وموقع التوصيل لتنفيذ الطلبات وخدمة العملاء. لا نبيع بياناتك. يمكنك طلب حذف حسابك من صفحة الحساب. (تُستكمل التفاصيل بعد المراجعة القانونية.)

٣. سياسة التوصيل
يُحسب رسم التوصيل حسب المسافة ويظهر قبل تأكيد الطلب. أوقات التوصيل تقديرية. يجب أن يكون العنوان ضمن مناطق التوصيل المفعّلة.

٤. الإلغاء والاسترداد
يمكن للعميل إلغاء الطلب ما دام قيد الانتظار. بعد القبول يُرسل طلب إلغاء تراجعه الإدارة. المبالغ المستردة تُضاف إلى المحفظة أو تُعاد نقداً حسب الحالة.

٥. شروط وفّرلي بلس
الاشتراك يتطلب تأكيد الإدارة ولا يُفعّل تلقائياً. تُحدد التوصيلات المجانية والخصومات في كل دورة عند تأكيدها. لخصم بلس الأولوية على العروض العامة في المتجر نفسه. يمكن طلب التجديد أو الإلغاء من صفحة بلس.

٦. التواصل
تظهر وسائل التواصل الرسمية في التطبيق وتحددها الإدارة.
TXT,
            'en' => <<<'TXT'
DRAFT for legal review — not published. This text is preliminary, must be reviewed and approved before launch, and is not final.

1. Terms of use
WAFFRLI lets you order products from participating stores for delivery. By using the app you agree to give accurate information (name, phone, address) and to use it lawfully.

2. Privacy
We collect your phone number, name, addresses, order history and delivery location to fulfil orders and support you. We do not sell your data. You can ask to delete your account from the Account page. (Details to be completed after legal review.)

3. Delivery policy
The delivery fee depends on distance and is shown before you confirm. Delivery times are estimates. Your address must be inside an active delivery area.

4. Cancellation and refunds
You can cancel an order while it is pending. Once accepted, you send a cancellation request that the team reviews. Refunds go to your wallet or are returned in cash, depending on the case.

5. WAFFRLI PLUS terms
A membership needs the team's confirmation and never starts automatically. Free deliveries and discounts are fixed for each cycle when it is confirmed. The PLUS discount has priority over general offers at the same store. Renewal and cancellation are requested from the PLUS page.

6. Contact
The official contact channels are shown in the app and set by the WAFFRLI team.
TXT,
        ],
    ],
];
