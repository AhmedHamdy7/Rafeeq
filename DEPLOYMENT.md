# RAFEEQ — تشغيل ونشر

> الملف ده بيوصف **العمليات اللي لازم تشتغل** عشان المنتج يعمل شغله، والإعدادات
> اللي من غيرها بيفشل — بعضها بصوت عالي وواحدة منهم **بالسكوت**.
>
> الكود كله مختبَر (849 اختبار). الحاجات اللي هنا **مش** بتتغطى باختبار، لأنها
> عن بيئة التشغيل مش عن المنتج. تفاصيل ليه في `tests/Feature/BackgroundWorkTest.php`.

---

## 1. العمليات المطلوبة

### أ. سيرفر الويب
```bash
php artisan serve          # للتطوير
# أو nginx/apache + php-fpm للإنتاج
```

### ب. عامل الطابور (Queue worker) — ⚠️ **غيابه فشل صامت**
```bash
php artisan queue:work --tries=3
```

**ليه ده أخطر بند في الملف:** `QUEUE_CONNECTION=database`، فالمهمة بتتكتب في جدول
`jobs` وتستنى عامل ياخدها. **لو مفيش عامل شغال:**

| اللي بيحصل | اللي المستخدم يشوفه |
|---|---|
| راكبة حافظة طلب، وسائقة نشرت رحلة مطابقة | **الإشعار عمره ما يوصل** |
| الصف بيقعد في `jobs` للأبد | **مفيش أي رسالة خطأ في أي مكان** |

الاختبارات بتعدّي على `QUEUE_CONNECTION=sync` (في `phpunit.xml`)، فالمهمة بتتنفّذ
فورًا والتأكيدات بتنجح. **ده مش سلوك الإنتاج.**

للمراقبة:
```sql
SELECT COUNT(*) FROM jobs;          -- المفروض يقرب من صفر
SELECT COUNT(*) FROM failed_jobs;   -- المفروض صفر
```

### ج. المجدول (Scheduler) — ⚠️ **غيابه فشل صامت كمان**
```cron
* * * * * cd /path/to/rafeeq && php artisan schedule:run >> /dev/null 2>&1
```

**من غيره:** `commutes:generate-trips` مابيشتغلش، فالأفق المتدحرج مايتحركش —
و**الرحلة المتكررة بتتوقف عن كونها قابلة للحجز بعد ٣٠ يوم من نشرها**. محدش بيلاحظ
لحد ما راكبة تحاول تحجز الشهر الجاي.

الأوامر المجدولة حاليًا (`routes/console.php`):

| الأمر | الوقت | لو ما اشتغلش |
|---|---|---|
| `commutes:generate-trips` | 3:00 ص القاهرة | الرحلات المتكررة تنتهي بعد الأفق |
| `memberships:roll-forward` | 3:30 ص القاهرة | تلات حاجات بتعطب بالسكوت — تحت |
| `trips:flush-locations` | كل ٣٠ ثانية | نقاط الـ GPS تقعد في الكاش وماتتكتبش (فخ #46). النتيجة: **نزاع عدم حضور مالوش دليل** — وده الغرض الوحيد اللي الداتا دي بتتجمع له |
| `trips:purge-locations` | 4:00 ص القاهرة | 🔒 **وعد الاحتفاظ (٩٠ يوم) مابيتحققش.** `trip_locations` سجل دقيقة بدقيقة لمكان ناس حقيقيين، وبعد ٩٠ يوم غرضه خلص — وسجل مالوش غرض حاجة تتسرّب أو تُطلب في محكمة أو تُستخدم لحاجة تانية، ومحدش وافق على أي واحدة من التلاتة |
| `ratings:reveal-due` | كل ساعة | 🔴 **التقييمات أحادية الجانب تفضل مخفية للأبد**، فالمتوسطات ماتتحركش والتقييم يبان مكسور من غير أي خطأ. والأهم: اللي مابيقيّمش بيبقى عنده **فيتو** على تقييم الطرف التاني — وأهدى طريقة تمنع مراجعة سيئة تبقى إنك ماتكتبش واحدة |
| `ratings:send-reminders` | كل ساعة | محدش بيتفكّر إن مهلة التقييم بتخلص — واللي مابيقيّمش بيفضل مخبّي تقييم الطرف التاني لآخر المهلة. التكرار آمن: تذكير واحد بس لكل حجز |
| `escort:arm-tonight` | 8:45 م القاهرة | مفيش كوريدور عليه مرافقة ليلية الليلة دي غير اللي حد من مكتب الأمان فعّله يدوي — وكارت الداشبورد هيقول "٠"، وده اللي بيخلّي الغياب يتلاحظ. التكرار آمن: نافذة واحدة بس لكل كوريدور في الليلة. بيتقفل من `safety.night_escort_enabled` |
| `files:purge-expired` | 4:30 ص القاهرة | 🔒 **وعد الاحتفاظ بالمستندات والأدلة مابيتحققش.** صور البطايق والرخص وصور البلاغات بتفضل للأبد بعد ميعاد `purge_after` — والعضو **بيشوف الميعاد ده** في التطبيق. بيمسح الملف ويسيب الصف بالهاش (`purged_at`). **مابيمسحش** مستند لسه تحت المراجعة، ولا دليل على بلاغ لسه مفتوح أو متصعّد |
| `demands:expire` | كل ساعة | طلبات الركوب المحفوظة اللي مهلتها خلصت بتفضل "نشطة" في قايمة الراكب للأبد (المطابقة نفسها بتتجاهلها بالتاريخ أصلًا). التكرار آمن |
| `payments:settle-cash` | كل ربع ساعة | 🔴 **إيراد المنصة من رحلات الكاش مابيتسجّلش خالص.** مفيش حجز كاش بيبقى `paid`، ومديونية الرسوم على السواقين مابتزيدش، وحد المديونية عمره ما بيوقف حد. بيسجّل الكاش بعد ما السائق يأكد الحضور بساعتين ومن غير اعتراض. التكرار آمن: مفتاح idempotency لكل حجز |
| `payments:reconcile-balances` | 3:30 ص القاهرة | فخ #39: رصيد السائق (projection) ممكن يبعد عن الـ ledger من غير ما حد ياخد باله. بيكتب `critical` في اللوج ويفشل — **مابيصلّحش** عن قصد |
| `model:prune` (بقايمة موديلات) | 4:45 ص القاهرة | 🔒 **مدد الاحتفاظ في ERD §18 مابتتحققش:** أكواد الدخول (٧ أيام) · الإشعارات وسجل الـ push (٩٠ يوم) · **محادثات الرحلات (١٢ شهر)** · webhooks الدفع (٩٠ يوم) · سجل الأمان (٢٤ شهر) · **سجل تدقيق الأدمن (٢٤ شهر)**. ⚠️ **الموديلات لازم تتسمّى** — `model:prune` لوحده بيدوّر في `app/Models` بس، وكل موديلاتنا في `app/Domains`، فكان هيشتغل ومايلاقيش حاجة ويقول نجح (فيه اختبار). ⚠️ **لو طبّقت صلاحية الـ Bible على `admin_actions` (`SELECT, INSERT` بس)**، الـ scheduler لازم يتصل بيوزر عنده `DELETE` على الجدول ده — وإلا الحذف هيفشل كل ليلة |

**⚠️ `memberships:roll-forward` غيابه أخطر من اسمه.** تلات حاجات:

| اللي مايحصلش | اللي المستخدم يشوفه |
|---|---|
| الطلبات اللي محدش ردّ عليها ما بتنتهيش | الراكبة مش قادرة تطلب تاني على نفس الرحلة، **وهي مستنية رد عمره ما هيجي** |
| مهل المغادرة ما بتتقفلش | عضو خطر بالمغادرة الشهر اللي فات **لسه في قائمة السائقة** |
| العضو الملتزم مابيتحجزلوش على الأيام الجديدة | **أخطرهم:** العضوة فاكرة إنها ملتزمة، وشاشة المجموعة بتقول كده، وفي صباح بعد ٣٠ يوم **العربية مابتوقفش لها** — لأن مفيش حجز |

**الترتيب مهم:** لازم `memberships:roll-forward` بعد `commutes:generate-trips` —
معكوسًا، حد مهلته خلصت الصبح ده هيتحجزله على رحلات الأسبوع الجاي لحظة قبل ما
يتشال من المجموعة، والحجوزات دي هتعيش أطول من العضوية. الترتيب ده **مختبَر**
في `BackgroundWorkTest`.

---

### د. أوامر بتتشغّل مرة واحدة بعد نشر 2026-10-07

```bash
php artisan migrate --force          # بيصلّح المسارات المكسورة اللي اتزرعت (500 في البحث)
php artisan demands:match-existing   # يطابق الطلبات المحفوظة القديمة مع الرحلات الموجودة → topMatches
php artisan demo:refresh             # بيئة تجربة بس: يحط حسابات التجربة على رحلة جاية (مرفوض في production)
```

`demo:refresh` كمان بيملّي حسابات عمر وأحمد: سواق وراكب، برحلات على الأيام الجاية، وبيكمّل عليها كل ما الأيام تعدّي، وبيقفل أي عمولة من أسابيع فاتت عشان مايتوقفوش. `demo:refresh` ينفع يتشغّل في أي وقت الداتا تبقى قديمة (الرحلة المحجوزة عدّت) — آمن يتكرر.

## 2. إعدادات لازم تتحدّد قبل الإنتاج

### ⛔ حاجات بتفشل **بصوت عالي** (مقصود)

الاتنين دول بيرموا exception في production عن قصد، عشان النشر من غيرهم مايمشيش
بالسكوت:

| الإعداد | لو مش مضبوط | السؤال المفتوح |
|---|---|---|
| `RAFEEQ_OTP_DRIVER` | **المصادقة كلها متوقفة** | في production: `akedly` (شوف «📨 أكواد الدخول عن طريق Akedly» تحت). `log` للـ local وstaging من غير مزوّد، و`http` لأي SMS gateway تاني: `RAFEEQ_SMS_URL` + `RAFEEQ_SMS_API_KEY` + `RAFEEQ_SMS_SENDER`، ولو المزوّد بيسمّي الحقول بأسامي تانية `RAFEEQ_SMS_FIELD_TO` / `_MESSAGE` / `_SENDER` / `_API_KEY`، ولو المفتاح في الـ body `RAFEEQ_SMS_AUTH=field` |
| `RAFEEQ_VIRUS_SCANNER` | **رفع أي مستند متوقف** | محرك فحص لسه ما اتحددش |

### 📨 أكواد الدخول عن طريق Akedly

إحنا اللي بنعمل الكود ونحفظه hash زي ما هو، وAkedly بيوصّله (WhatsApp الأول، وSMS لو WhatsApp فشل) عن طريق Headless API (`/api/v1.2/transactions/send` بالكود بتاعنا في `otp`). التحقق بيفضل عندنا (المدة، الـ ٣ محاولات، القفل، كود المراجعة)، وكل كود الشخص بيكتبه بيتبعت كمان لـ `/api/v1.2/transactions/verify` بعد الرد، صح أو غلط، لأن Akedly بيطلب كده وإلا ممكن يوقف الإرسال للرقم (`IDENTITY_TEMPORARILY_BLOCKED`). لو Akedly verify وقع، الدخول بيكمّل عادي.

| الإعداد | القيمة |
|---|---|
| `RAFEEQ_OTP_DRIVER` | `akedly` |
| `AKEDLY_API_KEY` | من Akedly: **Developers → API keys**. في `.env` بس، عمره ما يتكتب في git |
| `AKEDLY_PIPELINE_ID` | الـ **Integration ID** بتاع integration من نوع **Headless** |
| `AKEDLY_OTP_LANGUAGE` | `ar` (الافتراضي) أو `en`: لغة رسالة الكود |
| `AKEDLY_BASE_URL` | اختياري، الافتراضي `https://api.akedly.io` |
| `AKEDLY_TIMEOUT_SECONDS` | اختياري، الافتراضي `10` |

إعدادات الـ integration في لوحة Akedly:

- النوع **Headless**. الـ API key لازم يغطي الـ integration ده.
- **Security → Bot checks**: proof-of-work وTurnstile **مقفولين**. الاتنين محتاجين Shield SDK جوه التطبيق، والـ API بتاعنا مش بيبعتهم؛ لو اتفتحوا كل طلب كود هيرجع `503 AUTH_OTP_DELIVERY_FAILED` واللوج هيقول `POW_SOLUTION_MISSING` أو `TURNSTILE_TOKEN_MISSING`.
- **Server URL** (webhook) مش محتاجينه: النتيجة بتتقرر عندنا.
- قبل الإطلاق: اقفل developer mode، اشحن رصيد، وحوّل الـ integration لـ **Live**.

الأخطاء: أي `429` من Akedly (حدود الرقم أو الـ IP أو الـ integration، `IDENTITY_TEMPORARILY_BLOCKED`) بيرجع للتطبيق `429 TOO_MANY_REQUESTS` بالـ `Retry-After` بتاع Akedly. أي رفض تاني أو timeout أو circuit breaker بيرجع `503 AUTH_OTP_DELIVERY_FAILED` والكود بيتلغي. الـ IP بتاع المستخدم بيتبعت في `x-end-user-ip`، فلازم الـ proxy يبعت `X-Forwarded-For` صح (`trustProxies` مفتوح). اللوج بيكتب كود الخطأ بتاع Akedly بس، من غير الكود أو المفتاح؛ أخطاء الإعداد (`INVALID_API_KEY`، `PIPELINE_INACTIVE`، …) بتتكتب `error`.

local وstaging: `RAFEEQ_OTP_DRIVER=log` و`RAFEEQ_DEV_OTP_CODE=123456` زي ما هما. لو staging اشتغل على `akedly`، الكود الثابت بيتبعت هو نفسه عن طريق Akedly. رقم مراجعة المتاجر مابيتبعتلوش حاجة في أي driver.

### 🍎 دخول مراجعة المتاجر (F1-1)

Apple وGoogle بيراجعوا نسخة production ومش بيستقبلوا SMS بتاعتنا. رقم واحد بكود ثابت واحد، **شغّال في production عن قصد**:

| الإعداد | القيمة |
|---|---|
| `RAFEEQ_REVIEW_PHONE` | رقم مش بتاع حد حقيقي (مثلًا `01099990000`) |
| `RAFEEQ_REVIEW_OTP` | ٦ أرقام بالظبط |

بعدها مرة واحدة (وآمن يتكرر): `php artisan rafeeq:review-accounts` — بيعمل حساب المراجعة (راكبة موثّقة + سواقة معتمدة بعربية متراجعة ورحلة منشورة + كرسي محجوز) وسواقة تانية برحلة على نفس الـ corridor عشان البحث يلاقي نتيجة. الرقم ده **مابيتبعتلوش SMS**، وكل استخدام بيتسجّل warning في اللوج و`review_otp_issued` في security events. حدود الطلب والـ cooldown والمحاولات زي أي رقم. الرقم والكود بيتكتبوا في App Store Connect / Play Console (Review notes).

### ⚠️ حاجة بتشتغل **بجودة أقل** (قرار واعي)

| الإعداد | الافتراضي | الأثر |
|---|---|---|
| `RAFEEQ_GEO_ENGINE` | `straight_line` | كل المسافات والمدد خطوط مستقيمة بسرعة مفترضة (28 كم/س) |

ده **مابيرفضش** يشتغل في production عن قصد: تقدير سفر تقريبي منتج أقل جودة، بس
انقطاع مزوّد بيوقّف النشر كله أسوأ. لازم يبقى قرار واعي مش مفاجأة.

### التخزين

| الإعداد | الافتراضي | للإنتاج |
|---|---|---|
| `RAFEEQ_DOCUMENTS_DISK` | `documents` (محلي خاص) | `s3` |
| `RAFEEQ_PRESIGNED_DOCUMENT_URLS` | `false` | `true` مع S3 |

قرار D7: bucket خاص، **ممنوع** أي URL عام. المستندات بتتفحص وتُجرّد من الميتاداتا
قبل التخزين.

### 🔒 إعدادات PHP اللي الأمان بيتوقّف عليها

| الإعداد | القيمة | ليه |
|---|---|---|
| `memory_limit` | **≥ 256M** | ثلاث endpoints بتفك ضغط صور (توثيق الهوية · مستندات العربية · أدلة البلاغ). الصورة بتتحدّد بـ`rafeeq.verification.max_document_megapixels` (16 ميجابكسل = ~64MB bitmap) + النسخة المصغّرة + الملف نفسه. الحد الافتراضي 128M بيعدّي بالعافية، ومفيش هامش |
| `upload_max_filesize` · `post_max_size` | **≥ 10M** | أكبر مستند مسموح 8MB، وأكبر دليل 6MB. أقل من كده بيرفض الملف **قبل** Laravel يشوفه، فالرد بيبقى 413 خام مش الـ envelope |
| `max_execution_time` | ≥ 30 | إعادة ترميز صورة ١٦ ميجابكسل على CPU مشترك مش فورية |

**⚠️ فخ قنبلة الضغط:** صورة مضغوطة مابتقولش حاجة عن تكلفة فتحها. ٢٠٠ كيلوبايت JPEG ينفع تعلن ٢٠٠٠٠ × ١٥٠٠٠ بكسل، وGD بياخد ٤ بايت لكل بكسل = **١.٢ جيجابايت** قبل ما حد يتكلّم — وحد حجم الملف **مابيمنعهاش**، لأن الملف فعلًا صغير. الحماية في `ImageSanitiser`: الأبعاد بتتقرا من الهيدر وبتترفض **قبل** أي فك ضغط. لو رفعت `max_document_megapixels`، ارفع `memory_limit` معاها.

### العقد والقانونيات

| الإعداد | ملاحظة |
|---|---|
| `API_VERSION` | `1.0.0` — بيتغير بتغيّر `/v1` نفسه، مش بكل إصدار |
| `API_STAGING_URL` | اللي الفريق الخارجي هيوجّه Stoplight عليه |
| `RAFEEQ_TERMS_VERSION` / `RAFEEQ_PRIVACY_VERSION` | تغييرهم بيخلّي موافقة كل حساب "مستحقة" ويطلب قبول جديد |

---

## 3. قبل أول نشر

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
composer openapi                    # يولّد storage/app/openapi.json
```

**`config:cache` اتّم اختباره** — كل الإعدادات قابلة للتخزين المؤقت (عشان كده
`scramble.security_strategy` كلاس مش object، معيار #40).

### 🔴 حسابات الأدمن — بند إجباري قبل أي نشر

```sql
-- لازم يرجّع صفر. أي صف هنا = حساب تطوير مسافر مع الداتابيز.
SELECT email FROM admin_users
WHERE email IN ('admin@admin.com', 'omar@rafeeq.example')
   OR email LIKE '%@admin.com' OR email LIKE '%@example.%' OR email LIKE '%.test';
```

في التطوير المحلي بيتعمل أدمن ببيانات سهلة عن قصد (`admin@admin.com` / `password`)
عشان الوصول للداشبورد يبقى سريع. **الحساب ده `super_admin`** — يقدر يقرا كل مستندات
الهوية على المنصة ويعتمد سائقين ويوقف حسابات.

| لازم يتعمل | ليه |
|---|---|
| تُحذف كل حسابات التطوير | `admin@admin.com` / `password` أكثر ثنائي قابل للتخمين في الوجود |
| كل حساب حقيقي يتعمل بـ `admin:create` بس | بيفرض ١٢ حرف + حالة مختلطة + أرقام، وبيتأكد من الـ MFA قبل ما يعمل الحساب |
| يتأكد إن `mfa_confirmed_at` مش مضبوطة بالإيد لأي حساب | معناها "فلان أثبت إنه بيقدر يولّد أكواد" — ضبطها يدويًا بيحوّل العامل التاني لشكليات |

⚠️ **ولاحظ:** قيود الباسورد بتتفرض في `admin:create` بس — مفيش قيد على مستوى الداتابيز،
فأي صف بيتكتب مباشرة (زي حساب التطوير ده) بيعدّي من غير أي فحص.

---

## 4. حاجات لسه ناقصة (موثّقة، مش مسكوت عنها)

| البند | الحالة |
|---|---|
| **PHPStan level 8** | ⛔ **عمره ما اشتغل** — بينهار بصمت في البيئة الحالية (exit 1، صفر output). الخطة (Phase 0 بند 6) طالبته. Pint شغال، والحمايات في `ConventionsTest` و`OpenApiDocumentTest` بتغطي حاجات معيّنة بس **مش بديل** |
| **CI** | ✅ `.github/workflows/tests.yml` — Pint + كل الاختبارات على **MySQL 8.0** (نفس محرك الإنتاج) مع كل PR وكل push على `main`، بالتوازي (٤ عمليات، كل واحدة بداتابيز لوحدها) ≈ ٥ دقايق. **PHPStan مش فيه** لحد ما يشتغل (السطر اللي فوق) |
| **Docker compose** | ⛔ مؤجّل من Phase 0 |
| **بيئة staging** | ⛔ الخطة كانت بتقولها من نهاية Phase 2 — متأخرة |
| **مستند OpenAPI منشور** | ⛔ بيتولّد محليًا بس. الفريق الخارجي مش واصل له |
| **أرشفة `scheduled_trips`** | ⛔ فخ #14: بعد سنة هتبقى ملايين. محتاج job شهري (Phase 15) |
| **تنظيف المستندات المنتهية** | ✅ `files:purge-expired` (فوق). **اتحسم 2026-10-06:** ٩٠ يوم **من الرفع**، وبتتغيّر من الإعدادات (`verification.document_retention_days`) |
| **إنهاء الطلبات المنتهية** | ✅ `demands:expire` كل ساعة (فوق) |
| **الحد الأدنى للسن = 18** | ⚠️ **افتراض** مش قرار موثّق — محتاج تأكيد المنتج/القانوني |
| **سياسة الإلغاء** | ⚠️ الرسوم = صفر دايمًا. سؤال مفتوح 7 في الخطة §19، مؤجّل لـ Phase 8. **قرار واعي:** رسم مُخمَّن معناه فلوس بتتاخد من شخص حقيقي على أساس افتراض |
| **`effective_from = specific_date`** | ⚠️ الـ ERD بيذكرها لطلب نقطة الالتقاء، بس **مفيش عمود يحمل أي تاريخ**. منفَّذ `next_trip` بس؛ قبول الكلمة وتجاهلها كان أسوأ. محتاج قرار سكيمة |
| **إزالة عضو بواسطة السائق** | ⛔ الأعمدة موجودة (`status = removed`, `removal_reason`) بس مفيش endpoint. مش في نطاق Phase 7 حسب §889؛ الحظر في Phase 10 |
| **`commute_groups.seats_open`** | ⚠️ عدّاد مفكوك من غير كاتب واحد — **مش بيتقرا**. الـ API بيحسب المقاعد من أقرب رحلة جاية. لو احتجناه للسرعة لازم حد يملكه بجد |
| **فحص الباسورد المسرَّب (`admin:create`)** | ⚠️ **بيفشل مفتوح.** `uncompromised()` بيسأل Pwned Passwords API على الشبكة، ولو مش قادر يوصل Laravel بيعتبر الباسورد سليم. يعني على سيرفر من غير إنترنت خارج القاعدة دي **مش موجودة فعليًا**. لو ده الحال، لازم سياسة باسوردات بديلة للفريق |

---

## 5. مراقبة يستحق الانتباه

```sql
-- كفاءة كاش المسارات (مؤشر تكلفة المزوّد)
SELECT AVG(hit_count), COUNT(*) FROM route_cache;

-- الأفق: أي رحلة منشورة أفقها قديم = المجدول مش شغال
SELECT COUNT(*) FROM commute_schedules
WHERE generated_until < CURDATE() + INTERVAL 7 DAY;

-- 🔴 أعضاء ملتزمين من غير حجز على أقرب يوم من أيامهم = memberships:roll-forward
-- مش شغال. الرقم ده المفروض صفر؛ أي حاجة فوق الصفر معناها حد هيستنى عربية
-- مش جاية له.
SELECT COUNT(*) FROM group_members gm
JOIN commute_groups cg ON cg.id = gm.commute_group_id
WHERE gm.status = 'active' AND gm.role = 'every_week'
  AND NOT EXISTS (
      SELECT 1 FROM bookings b
      JOIN scheduled_trips st ON st.id = b.scheduled_trip_id
      WHERE b.passenger_user_id = gm.user_id
        AND st.commute_offer_id = cg.commute_offer_id
        AND b.status = 'confirmed'
        AND st.departure_at > NOW()
  );

-- مهل مغادرة فاتت ولسه مفتوحة = نفس الأمر مش شغال
SELECT COUNT(*) FROM group_members gm
JOIN commute_groups cg ON cg.id = gm.commute_group_id
WHERE gm.status = 'notice_given'
  AND DATE_ADD(gm.notice_given_at, INTERVAL cg.notice_period_days DAY) < NOW();

-- طابور التوثيق
SELECT COUNT(*) FROM user_verifications WHERE status = 'pending';

-- أحداث أمان عالية الخطورة
SELECT event_type, COUNT(*) FROM security_events
WHERE risk_level = 'high' AND created_at > NOW() - INTERVAL 1 DAY
GROUP BY event_type;
```

---

## 6. Phase 1 of the 2026-11-28 brief: Redis, Horizon, Pulse, the outbox publisher

> Steps for the VPS (production `/var/www/rafeeq` and staging `/var/www/rafeeq-staging`). Nothing here
> was run on a server; do them by hand, staging first.

### أ. Redis: two instances, not one

| Instance | Port | `maxmemory-policy` | Persistence | Holds |
|---|---|---|---|---|
| queue + locks + rate limits | 6379 | `noeviction` | `appendonly yes` | Horizon jobs, `Cache::lock`, `withoutOverlapping`/`onOneServer` mutexes, rate-limit counters (`CACHE_LIMITER=redis_durable`) |
| cache | 6380 | `allkeys-lru` | none | the cache store (`CACHE_STORE=redis`), ETag boundaries, route caches in memory |

Cache pressure must never evict a job or a lock, which is why one instance per policy (a policy is
per instance, not per database number).

```bash
sudo apt install redis-server php8.4-redis
sudo cp /etc/redis/redis.conf /etc/redis/redis-cache.conf
# redis.conf: port 6379, maxmemory 256mb, maxmemory-policy noeviction, appendonly yes
# redis-cache.conf: port 6380, maxmemory 512mb, maxmemory-policy allkeys-lru, appendonly no, save ""
sudo systemctl enable --now redis-server
sudo systemctl enable --now redis-server@cache   # or a second unit pointing at redis-cache.conf
```

`.env` on both servers (see `.env.production.example`):

```dotenv
QUEUE_CONNECTION=redis
CACHE_STORE=redis
CACHE_LIMITER=redis_durable
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_CACHE_HOST=127.0.0.1
REDIS_CACHE_PORT=6380
RAFEEQ_OUTBOX_QUEUE=high
DB_READ_REPLICA=false
```

`REDIS_CLIENT` can stay unset: `phpredis` when the extension is installed, `predis` otherwise (it is
in `composer.json`). Staging and production must not share a Redis instance unless their
`REDIS_PREFIX` and `CACHE_PREFIX` differ.

### ب. Horizon replaces `queue:work`

```bash
sudo cp deploy/systemd/rafeeq-horizon.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl disable --now rafeeq-queue
sudo systemctl enable --now rafeeq-horizon
```

Two supervisors (`config/horizon.php`): `outbox` works only the `high` queue (the live publisher,
`PublishOutboxEvent`), `workers` takes `high` then `default`. The deploy script already runs
`php artisan horizon:terminate` so Horizon restarts on the new release. Drain the old `jobs` table
once before switching (`php artisan queue:work --stop-when-empty`).

Dashboard: `/admin/horizon` and `/admin/pulse`, for staff with the `system.maintain` permission
(same sign-in, MFA and idle rules as the rest of the dashboard). Pulse writes to the `pulse_*` tables
(`php artisan migrate`), and its slow-query threshold is `PULSE_SLOW_QUERIES_THRESHOLD`.

### ج. The scheduler

Every scheduled command now runs `withoutOverlapping()->onOneServer()`; `onOneServer` needs a shared
lock store, which is the Redis `default` connection above. `outbox:publish` runs every 30 seconds as
the backstop for the live publisher.

### د. The read connection

Aggregates (`/home`, `/driver/home`) read through the `read` connection. With `DB_READ_REPLICA=false`
(the default) it is the primary's own connection. When a replica exists, set
`DB_READ_REPLICA=true` and `DB_READ_HOST`/`DB_READ_PORT`/`DB_READ_USERNAME`/`DB_READ_PASSWORD`.

### هـ. `model:prune`

`IdempotencyKey` (24 h) and `UndoToken` (1 h) are on the explicit prune list in `routes/console.php`
with the others. Nothing extra to configure.

### و. After deploying phase 1

```bash
php artisan migrate --force
php artisan horizon:terminate
```

The migrations rename the commitment values (`trial` → `one_ride`, `recurring` → `every_week`,
group role `member` → `every_week`) and split the trip status into `status`, `intake` and
`operation` (BC-11). Both are reversible (`migrate:rollback`).

## 7. One-time rebuild for the new-design schema (2026-12-02)

The first deploy of `feat/new-design` must **rebuild** each database, staging and production, not migrate it. The original migrations were edited in place: ULID columns became `ascii_bin`, times `DATETIME`, money `bigint`, and six dead tables were removed. A plain `migrate` on an existing database skips those edits and leaves the old types behind. Every server is empty of real users (owner, 2026-12-02), so nothing is lost.

On each server, after the code is deployed and before the queue and scheduler start again:

```bash
php artisan down
php artisan migrate:fresh --seed --force
php artisan optimize:clear
php artisan optimize
php artisan queue:restart
php artisan up
```

**Then check:**
- `php artisan migrate:status` shows every migration as run.
- `php artisan tinker --execute="echo DB::selectOne(\"select count(*) n from information_schema.columns where table_schema = database() and (data_type = 'timestamp' or (column_type = 'char(26)' and collation_name <> 'ascii_bin'))\")->n;"` prints `0`.
- The dashboard opens, and sign-in with a seeded test account works.

**Afterwards:** later deploys go back to the normal `deploy.sh`, which runs `migrate --force`.
