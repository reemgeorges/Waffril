# المرحلة 7.1: منع الدفع للمطعم مرتين (26/12/2026)

- **الفرع:** `claude/restaurant-payment-hold` من `main` (`c1d6f79`). لم يُدمج ولم يُنشر.
- **البيانات:** تجريبية فقط، على قواعد معزولة.

## 1. النتيجة

**الخطر مؤكد وأُغلق على الخادم.** كان السائق الثاني يرى «ادفع للمطعم» ومطالبة السائق الأول تنتظر المراجعة. الآن يرفض الخادم أي تأكيد دفع ما دام هناك احتمال أن غيره دفع، ويقول التطبيق للسائق «لا تدفع» مع السبب.

لا يستطيع الخادم أن يمنع تسليم نقود باليد من سائق بلا اتصال. إذا حدث ذلك تُسجَّل مطالبة لكل سائق، ولا تُعتمد إلا واحدة.

## 2. كيف يعمل

| الحالة | ماذا يحدث | كيف تنتهي |
|---|---|---|
| مطالبة تنتظر المراجعة | يتوقف الدفع لأي سائق آخر، ويصله إشعار | قبول: الدفعة باسم من دفع. رفض: يصل السائق إشعار بأن الدفع ممكن |
| نُقل الطلب ولم تصل أي مطالبة بعد | تسأل اللوحة من ينقل الطلب: هل دفع السائق السابق؟ | انظر أدناه |
| السائق الثاني دفع فعلاً قبل أن يعرف | يرسل مطالبة ولو كان الطلب معه | قرار الإدارة |

**السؤال عند نقل الطلب أو سحبه من السائق:**

- **لا، تأكدت:** يستطيع السائق التالي الدفع.
- **نعم:** تُسجَّل مطالبة للمراجعة، ولا يُسجَّل أي دفع.
- **غير معروف بعد:** يتوقف الدفع حتى يُعرف الجواب. وهذا هو الحكم أيضاً إن لم يصل جواب.

التوقف يخص الدفع وحده: الاستلام والتسليم مستمران. لا تُقبل أي مطالبة تلقائياً. الدفعة تُنسب لمن دفع، وواحدة فقط لكل طلب، ولم تتغير حسابات التسوية.

## 3. ما يلزم من فريق العمليات

1. اسأل السائق أو المطعم **قبل** اختيار «لا، تأكدت». الجواب الخاطئ يعيد الخطر.
2. إذا ظهر في الطلب «موقوفة: هل دفع…؟»: تأكد، ثم اضغط **«لم يُدفع للمطعم بعد»** واكتب من أكّد ذلك. تكفي صلاحية إسناد الطلبات.
3. سائق دفع ولم يضغط «دفعت»: من صفحة الطلب ← المزيد ← **«السائق دفع للمطعم»**، ثم القرار من المالية ← دفعات المطاعم المتأخرة.
4. راجع المطالبات بسرعة: السائق التالي ينتظر القرار.

## 4. بقية ملاحظات مطوّر Flutter

| الملاحظة | النتيجة |
|---|---|
| 1.2 لا يُعرف لمن الدفعة | حقل `confirmed_by_me` |
| 1.3 إشعار المطالبة دون رقمها، ولا قراءة لمطالبة واحدة | `claim_id` في الإشعارات، و`GET restaurant-payment-claims/{id}` |
| 1.3 سائق دفع ولم يضغط | إدخال من اللوحة (البند 3) |
| ثغرة وجدناها: تأكيد السائق الأول أثناء نقل الطلب كان يُقبل بعد النقل | يُرفض الآن، ويتحول في التطبيق إلى مطالبة |

## 5. الخصوصية (الإصدار 6، غير منشور)

عُدّلت المسودتان العربية والإنجليزية: محاولة الطلب بعد أن ينهي الخادم الجلسة، ودفعات المطاعم المتأخرة عند السائق، ورمز FCM عند السائق.

**وافق المالك في 26/12/2026** على حذف محاولة الطلب من هاتف العميل بعد 7 أيام. ينفّذها تطبيق العميل، ولا تُنشر الجملة قبل ذلك.

**يبقى قرار للمالك:** مدة حفظ دفعات المطاعم المتأخرة على الخادم.

## 6. الاختبارات

| ما شُغّل | النتيجة |
|---|---|
| كل اختبارات الواجهة الخلفية على SQLite | 1332 اختباراً: 1290 ناجحة، 42 متخطّاة هنا. فشلت 3 في الجولة الأولى (عدد الروابط، طلب Bruno، ترجمة ناقصة)، ثم صُحّحت ونجحت عند إعادتها |
| تزامن حقيقي على MySQL 8.0، كل طرف عملية واتصال مستقلان | 7 اختبارات ناجحة، منها 3 جديدة |
| الدفع والعروض وقاعدة البيانات على MySQL | ناجحة، بعد تصحيح بيانات اختبار وترتيب مقارنة |
| وثائق API وتنسيق الكود، والتراجع عن الترحيل وإعادته | ناجحة |

السباقات الجديدة: مطالبة مع دفع السائق الثاني (8 جولات بتوقيت متدرج)، ونقل الطلب مع دفع السائقَين (8)، وإجابة الإدارة مع مطالبة متأخرة ودفع (6). في كل الجولات: دفعة واحدة على الأكثر، ولا دفعة تُقبل بعد مطالبة معلّقة، ولا مطالبة تُعتمد وحدها.

لم يُجرَّب: هاتف حقيقي، إشعار FCM حقيقي، الإنتاج.

## 7. تطبيقا Flutter

- **السائق:** تعديل مطلوب، وكله في `WAFFRLI_PHASE_7_1_DRIVER_MOBILE_HANDOFF.md`. الأهم: احترام `on_hold`، وتحويل الرفض `restaurant_payment_on_hold` إلى مطالبة بدل حذف الطلب.
- **العميل:** لا تعديل في الواجهة. تعديل صغير داخل التطبيق: حذف محاولة الطلب بعد 7 أيام.
- لم يُحذف أو يُغيَّر اسم أي حقل. التطبيق القديم يرى `can_confirm: false` وتصله رسالة «لا تدفع».

## 8. الملفات (داخل `backend/`)

- **جديد:** الترحيل `2026_12_29_100000_create_restaurant_payment_checks_table.php` (جدول وعمود جديدان، دون مساس بالبيانات)، `app/Models/RestaurantPaymentCheck.php`، `app/Services/Driver/RestaurantPaymentHoldService.php`، `tests/Feature/Driver/RestaurantPaymentHoldTest.php`.
- **معدّل:** `RestaurantPaymentService.php`، `RestaurantPaymentClaimService.php`، `OrderAdminService.php`، `DeliveryOfferService.php`، `AdminAlerts.php`، متحكما الطلبات والمطالبات للسائق ومواردهما، `DriverRestaurantPaymentClaimUpdate.php`، نموذجا `Order` و`RestaurantPaymentClaim`، صفحات الطلبات والمطالبات في اللوحة، المسارات، نصوص `lang`، وثائق API وقاعدة البيانات والخصوصية، والاختبارات.

الدالة الأساسية بعد التعديل (`RestaurantPaymentService::confirm`):

```php
public function confirm(Driver $driver, int|string $orderId, string $storedAmount, ?string $currencyCode, ?string $operationId): array
{
    $order = $this->deliveries->ownOrder($driver, $orderId);

    return DB::transaction(function () use ($driver, $order, $storedAmount, $currencyCode, $operationId) {
        $order = Order::query()->whereKey($order->id)->lockForUpdate()->with(['currency', 'branch'])->firstOrFail();
        // The order may have been given to another driver while this request waited for the lock.
        if ((int) $order->driver_id !== (int) $driver->id) {
            throw new BusinessRuleException(__('messages.driver.order_not_found'), 404);
        }
        $existing = OrderRestaurantPayment::query()->where('order_id', $order->id)->first();
        if ($order->restaurant_payable_amount === null) {
            throw new BusinessRuleException(__('messages.driver.restaurant_payment.not_applicable'), 409, errorCode: 'restaurant_payment_not_applicable');
        }
        if ($currencyCode !== null && strtoupper($currencyCode) !== strtoupper((string) $order->currency->code)) {
            throw new BusinessRuleException(__('messages.driver.restaurant_payment.currency_mismatch', ['currency' => $order->currency->code]), 422, errorCode: 'restaurant_payment_currency_mismatch');
        }
        $expected = Money::of((string) $order->restaurant_payable_amount);
        if ($existing !== null) {
            if (! Money::of((string) $existing->amount)->isEqualTo($storedAmount)) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.already_confirmed'), 409, errorCode: 'restaurant_payment_already_confirmed');
            }

            return ['payment' => $existing, 'replayed' => true];
        }
        if (! in_array($order->status, [OrderStatus::Assigned, OrderStatus::PickedUp, OrderStatus::DriverArrived], true)) {
            throw new BusinessRuleException(__('messages.driver.restaurant_payment.not_allowed'), 409, errorCode: 'restaurant_payment_not_allowed');
        }
        if (RestaurantPaymentHoldService::currentFresh($order) !== null) {
            throw new BusinessRuleException(__('messages.driver.restaurant_payment.on_hold'), 409, errorCode: 'restaurant_payment_on_hold', current: ['restaurant_payment' => self::present($order)]);
        }
        if (! $expected->isEqualTo($storedAmount)) {
            throw new BusinessRuleException(__('messages.driver.restaurant_payment.amount_mismatch', [
                'amount' => Denomination::presentString((string) $expected, $order->currency).' '.$order->currency->code,
            ]), 422, errorCode: 'restaurant_payment_amount_mismatch');
        }

        try {
            $payment = OrderRestaurantPayment::query()->create([
                'order_id' => $order->id, 'driver_id' => $driver->id,
                'store_id' => $order->branch->store_id, 'branch_id' => $order->branch_id,
                'currency_id' => $order->currency_id, 'amount' => Money::toStorage($expected),
                'operation_id' => $operationId, 'confirmed_at' => now(),
            ]);
        } catch (QueryException) {
            // A concurrent identical confirmation won the unique index.
            return ['payment' => OrderRestaurantPayment::query()->where('order_id', $order->id)->firstOrFail(), 'replayed' => true];
        }

        return ['payment' => $payment, 'replayed' => false];
    }, 3);
}
```
