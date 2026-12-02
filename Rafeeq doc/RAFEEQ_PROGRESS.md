# RAFEEQ — متابعة التنفيذ (Progress Tracker)

> **الغرض:** الملف ده هو مصدر الحقيقة لـ "وصلنا فين؟". بيتحدّث مع كل خطوة تنفيذ حقيقية
> (مش مع كل سطر كود). لو عايز تعرف الحالة دلوقتي، اقرا القسم "الحالة الحالية" بس.
>
> **المصادر المعتمدة (لا تتغيّر إلا بقرار صريح):**
> `RAFEEQ_MASTER_PLAN.md` (القرارات D1–D20) · `RAFEEQ_ENGINEERING_BIBLE.md` (كل عمود + 64 فخ) ·
> `RAFEEQ_ERD.md` (57 جدول / 71 migration / 14 مجموعة)

---

## المعايير الملزمة — راجعها قبل أي PR/تعديل

هذه خلاصة الاتفاقيات من الـ Engineering Bible. أي كود جديد لازم يتوافق معاها:

| # | المعيار | التفصيل |
|---|---|---|
| 1 | **IDs** | `ULID` لكل الجداول العامة (`HasUlids` trait) — إلا الجداول 1:1 الموثّقة اللي بتستخدم الـ FK نفسه كـ PK (مثل `driver_profiles.user_id`, `attendance.booking_id`, `trust_scores.user_id`) |
| 2 | **الفلوس** | `bigint` بالقروش دايمًا، عمود اسمه `..._piastres`. ممنوع `float`/`decimal` للفلوس |
| 3 | **الوقت** | تخزين UTC. الجداول اللي فيها تكرار (`commute_schedules`) تخزن الوقت المحلي + `timezone` منفصلين، والـ UTC بيتحسب وقت التوليد بس. `CarbonImmutable` في كل حتة |
| 4 | **Enums** | `varchar` + PHP 8.3 backed enum + `casts()`. ممنوع MySQL `ENUM` |
| 5 | **الترميز** | `utf8mb4` / `utf8mb4_unicode_ci` في كل الجداول |
| 6 | **الفهارس** | كل Foreign Key لازم index صريح (Laravel مش بيعمله لوحده) |
| 7 | **الجغرافيا** | `POINT SRID 4326` + `SPATIAL INDEX`، بالإضافة لأعمدة `lat`/`lng` decimal مكرّرة عمدًا للفلترة السريعة (bbox). كل استعلام جغرافي وراء `GeoQueryEngine` — ممنوع `ST_*` أو `DB::raw` جغرافي في أي مكان تاني |
| 8 | **التشفير** | `national_id`, `licence_number`, `push_token` → عمود `_encrypted` (Laravel `encrypted` cast) + عمود `_hash` (sha256) منفصل للبحث عن التكرار من غير فك تشفير |
| 9 | **سجلات غير قابلة للتعديل** | `booking_events`, `verification_logs`, `driver_fee_ledger`, `admin_actions`, `safety_events`, `incident_evidence` → INSERT فقط، مفيش UPDATE/DELETE |
| 10 | **التسمية** | جداول: جمع snake_case · أعمدة: مفرد snake_case · FK: `{singular}_id` · Boolean: `is_/has_/can_` · تواريخ: `_at` (لحظة) / `_date` (يوم) |
| 11 | **الحسابات الحساسة** | مفيش رقم سحري في الكود — كل رقم إعداد (رسوم، حدود، مهلات) في `platform_settings` |
| 12 | **الطبقات** | Controller رفيع (4 أسطر) → Form Request (تحقق) → Policy (تفويض) → Action (منطق) → Resource (شكل الخرج). الدومين النقي (`app/Domains/*/Enums`, `ValueObjects`) ممنوع يعرف Laravel/Illuminate |
| 13 | **الأمان الحرج** | استبعاد صارم (women-only, blocked_users) في الاستعلام نفسه مش post-filter · `commute_demands` سري تمامًا (مفيش endpoint للسائقة) · double-blind ratings بـ `whereNotNull('visible_at')` |
| 14 | **أعمدة الجغرافيا في Laravel 13** | مفيش `$table->point()` — استخدم `$table->geography('col', subtype: 'point', srid: 4326)` (بيتحول لـ `ref_system_id` تلقائيًا على MariaDB، و`srid` على MySQL 8) |
| 15 | **timestamp إجباري بدون default** | استخدم `$table->dateTime(...)` مش `$table->timestamp(...)` لأي عمود `NOT NULL` من غير default حقيقي — MariaDB/MySQL بيدّوا default ضمني للعمود التاني+ من نوع TIMESTAMP في نفس الجدول، وده بيتعارض مع `NO_ZERO_DATE`. الأعمدة الـ nullable مش متأثرة، و`timestamps()` الافتراضية في Laravel nullable أصلاً فمعندهاش المشكلة |
| 16 | **بيئة التطوير المحلية** | MariaDB 10.4.27 (مش MySQL 8 حرفيًا) — تم التحقق: POINT/SPATIAL INDEX، JSON، generated columns، CHECK constraints، و`ST_Distance_Sphere` كلها شغالة. اختبارات الـ Feature بتشتغل على قاعدة بيانات حقيقية `rafeeq_testing` مش SQLite (`phpunit.xml`) — لأن الشكل الجغرافي مش قابل للمحاكاة على SQLite |
| 17 | **تسمية جدول الجلسات** | جدول تتبّع refresh tokens اسمه `auth_sessions` **مش** `sessions` — عشان يتفادى تعارض الاسم مع جدول `sessions` الافتراضي في Laravel (تخزين جلسات الويب، لازم لداشبورد الأدمن Livewire). قرار موافَق عليه من المستخدم في 2026-09-19 |
| 18 | **الموديلات والـ Factories** | الموديلات في `app/Domains/{Domain}/Models/`، مش `app/Models/`. الـ Factories فضلت flat في `database/factories/{Model}Factory.php` (زي العادة الافتراضية)، وضفنا `Factory::guessFactoryNamesUsing()` في `AppServiceProvider::boot()` عشان الـ resolution يلاقيها — من غير كده Laravel بيدوّر على namespace متداخل مطابق لمسار الموديل ومش هيلاقيها |
| 19 | **`Attribute::set()` اللي بيرجّع أكتر من مفتاح** | لو virtual accessor (زي `national_id` في `DriverProfile`) بيرجّع array فيه أكتر من عمود حقيقي (مثلاً `national_id_encrypted` + `national_id_hash`)، Eloquent بيعمل `array_merge` مباشر جوّه `$attributes` — **من غير** ما يعدّي على الـ cast بتاع كل عمود. لو حطيت `'encrypted'` cast على العمود ده في `casts()`، هيتخزن **plaintext من غير تشفير** بصمت. الحل: شفّر يدويًا جوّه الـ accessor/mutator نفسه بـ `Crypt::encryptString()`/`decryptString()`، ومتحطش cast منفصل على العمود ده |
| 20 | **سجلات append-only** | استخدم `App\Domains\Shared\Concerns\IsAppendOnly` trait + `const UPDATED_AT = null;` للجداول المعلّمة 🔒 **INSERT-only صراحة** (`verification_logs`, `booking_events`, `driver_fee_ledger`, وهيتكرر مع `admin_actions` في مجموعة ⑭). لكن `safety_events` و`incident_evidence` موثّقين "مايتحذفوش أبدًا" بس **مش** INSERT-only — استخدم `PreventsDeletion` trait الأخف بدل كده (بيسمح بالـ update، بيمنع الـ delete بس) |
| 21 | **أسماء جداول مفردة** | بعض جداول الـ ERD اسمها مفرد عمدًا (`route_cache`, وهيتكرر مع `driver_fee_ledger` في مجموعة ⑩) لكن Eloquent بيخمّن الاسم بصيغة الجمع تلقائيًا (`route_caches`). لازم `protected $table = '...';` صريح في أي موديل زي كده — راجع الاسم من الـ ERD حرفيًا قبل كل migration جديدة |
| 22 | **طول اسم الـ index** | MySQL/MariaDB بيرفض أي اسم index/constraint أطول من 64 حرف. أي `unique([...])` على 3 أعمدة أو أكتر بأسماء طويلة (زي `group_attendance`) لازم اسم صريح مختصر كـ argument تاني — من غيره Laravel بيولّد اسم طويل أوي وبيفشل الـ migration |
| 23 | **اتجاه إشارة `diffInSeconds` في Carbon** | في Carbon الحديث، `$a->diffInSeconds($b)` ممكن ترجع بالسالب حسب اتجاه المقارنة (مش absolute value زي القديم). أي حساب "مدة استجابة" أو فرق وقت لازم يتلف بـ `abs()` صراحة، متعتمدش على الإشارة الافتراضية |
| 25 | **الكتابة في أعمدة الجغرافيا** | `SpatialPoint::set()` بيرجّع **WKB blob كـ string** (SRID 4 بايت + WKB) مش `Expression` بـ `ST_GeomFromText()`. السبب: Eloquent بيخزّن قيمة الـ cast في الكاش **بس لو المدخل كان object** — فلو بعت array، الـ Expression بتفضل في الـ attributes والقراءة بترجع `null` لحد ما تعمل `fresh()`. الـ blob بيخلّي القراءة مسار واحد في الحالتين |
| 26 | **ترويسات الأخطاء** | `ApiResponse::error()` لازم تمرّر `$e->getHeaders()` — من غيرها 429 بيفقد `Retry-After` و405 بيفقد `Allow` و401 بيفقد `WWW-Authenticate` |
| 27 | **كود الخطأ مقابل الـ status** | ممنوع أي 4xx يرجع `SERVER_ERROR` — العميل هيفتكرها قابلة لإعادة المحاولة. `ErrorCode::fromHttpStatus()` بترجع لفئة الـ status (4xx → `BAD_REQUEST`) مش لـ `ServerError` |
| 28 | **موديلات الـ session guard** | أي موديل مربوط بـ guard نوعه `session` (زي `AdminUser`) لازم عمود `remember_token` — `SessionGuard::logout()` بيقرا `getRememberToken()` دايمًا، وده بيرمي `MissingAttributeException` تحت `Model::shouldBeStrict()` |
| 29 | **كاش الإعدادات** | ممنوع تخزّن الـ `$default` بتاع المستدعي جوّه الكاش — خزّن قيمة الصف بس وطبّق الـ default بعد الكاش، وإلا أول fallback هيتجمّد للأبد ويترد على كل المستدعيين بعد كده |
| 35 | **تصفير حالة المصادقة في الاختبارات** | جوّه اختبار واحد، الـ app بيتعاد استخدامه بين الطلبات، فحاجتين بيتسربوا: (أ) `RequestGuard` (اللي هو `auth:sanctum`) بيحفظ اليوزر اللي حلّه، فاختبار بيتأكد إن حاجة **بتقفل** الوصول (logout، إلغاء جهاز) بيعدّي وهو غلط · (ب) `Authenticate` middleware بيستدعي `shouldUse($guard)` اللي بيغيّر الـ **guard الافتراضي** لباقي العملية، فطلب على مسار **مالوش auth middleware** بيحلّ التوكن برضه. `Tests\TestCase::call()` بيصفّر الاتنين قبل كل طلب — بيرجّع سلوك الإنتاج (كل طلب بيبوّت app جديد) مش بيلتف حواليه. **وكمان:** `withToken()` بيحط هيدر **افتراضي** على الـ test case، فأي طلب "مجهول" بعده لازم `withoutToken()` صريح |
| 36 | **قيد CHECK بدل القيمة الافتراضية الوهمية** | لو عمود لازم يفضل فاضي لحد خطوة لاحقة في الـ flow، خليه `nullable` + `CHECK` بيربط اكتمال الحالة بامتلائه — **مش** قيمة placeholder. مثال حي: `users.gender` لو اتحطت `prefer_not_to_say` مؤقتًا كانت هتستبعد ست صامتًا من مطابقة النساء، لأن دي إجابة حقيقية مش "مش متجاوبة" |
| 37 | **إلغاء الجلسة لازم يمسح التوكن كمان** | تعليم `auth_sessions.revoked_at` لوحده بيمنع الـ refresh بس — الـ access token اللي في إيد السارق بيفضل شغال لحد ما ينتهي لوحده. عشان كده اسم توكن Sanctum = `auth_session.id`، و`AuthSession::revoke()` بتمسح الصف والتوكن مع بعض |
| 38 | **التعليق فوق قاعدة التحقق = توثيق API** | Scramble بينشر التعليق اللي فوق كل سطر في `rules()` كوصف الحقل في المستند اللي الفريق الخارجي بيقراه. يعني التعليقات هناك **مكتوبة للعميل** مش للصيانة — أي شرح داخلي (فخاخ، أسباب اختيار قاعدة على تانية) مكانه docblock الكلاس. نفس الكلام على الـ Resources والـ Actions اللي شكل خرجها بيتستنتج |
| 39 | **`Rule::in` لوحدها مش بتحدد نوع** | `['nullable', Rule::in([...])]` بيحدد القيم المسموحة بس من غير أي نوع مُعلَن — لا في التحقق ولا في العقد. لازم `'string'` (أو `'integer'`) جنبها. ولو القيم جاية من enum، `Rule::enum(X::class)->only([...])` أفضل: بيحدد النوع والمجموعة مع بعض، وبيمنع إضافة case جديدة من إنها توسّع المسموح بالسكوت |
| 40 | **ممنوع object في ملف config** | Laravel بيسيريالايز الـ config بـ `var_export` وقت `config:cache`، وده ما بيعرفش يعبّر عن object. أي إعداد محتاج object لازم يبقى class string والـ object يتبني في الكلاس — حتى لو توثيق الحزمة نفسه موصّي بغير كده (حصل فعلاً مع `scramble.security_strategy`) |
| 41 | **`sometimes` بيقتل `required_with`** | `sometimes` معناه "تحقّق **لو موجود**" — فبيتخطّى مجموعة قواعد الحقل بالكامل لما الحقل يكون غايب. يعني `required_with` على النص الغايب من زوج (زي `lat`/`lng`) عمره ما بيشتغل: إرسال نص الزوج بيتقبل ويُتجاهل بالسكوت. لأي زوج مترابط استخدم `nullable` + `required_with`، مش `sometimes` |
| 42 | **أي قائمة لازم ترتيب ثابت** | `latest()` على `created_at` (دقة ثانية) بيتعادل لصفوف اتعملت في نفس الثانية، والداتابيز بترجّعهم بأي ترتيب. ده اللي بيخلّي القائمة المصفّحة تكرّر أو تفوّت صفوف بين الصفحات. لازم tiebreak على الـ id (أو أي عمود فريد) مع أي `orderBy` على عمود ممكن يتعادل |
| 43 | **الهيلبرز المشتركة في `tests/Pest.php` بس** | function عامة معرّفة في ملف اختبار موجودة **بس** لما الملف ده يتجمّع. أي هيلبر بيستخدمه أكتر من ملف لازم يبقى في `Pest.php`، وإلا تشغيل ملف لوحده بيفشل على هيلبر شايفه في المحرّر |
| 24 | **`hasMany`/`hasOne` من موديل بـ PK غير قياسي** | لو الموديل الأب مفتاحه الأساسي مش `id` (زي `DriverProfile` اللي مفتاحه `user_id`)، Eloquent بيخمّن اسم الـ FK بصيغة `{model}_{primary_key}` (يعني `driver_profile_user_id`!) مش `driver_profile_id`. أي `hasMany`/`hasOne` من موديل زي ده **لازم** يحدد الـ FK والـ local key صراحة: `hasMany(Vehicle::class, 'driver_profile_id', 'user_id')`. الفخ ده اتكشف متأخر في الـ seeder لأن الاختبارات كانت بتستخدم اتجاه العلاقة العكسي (`belongsTo`) بس |

---

## الحالة الحالية

**آخر تحديث:** 2026-10-06 · **1,612 اختبار خضرا (على MySQL 8.0 — نفس محرك الإنتاج)** · 124 endpoint للموبايل (+ صفحة ويب عامة واحدة) + داشبورد Livewire (كل الأقسام اللي مش محجوزة)
**الوضع:** ✅ **Phase 0 · 1 · 2 · 3 · 4 · 5 · 6 · 7 · 11 مكتملات + Phase 13 (كل اللي مش محجوز — فاضل المدفوعات والكوريدورات) + Phase 12 (كل اللي مش محتاج مزوّد رسايل) + Phase 10 (ناقصها درجة الثقة) + **Phase 9** ✅ + تسليم OpenAPI.** **قرارات 2026-10-06 اتحسمت:** الرسوم بتتخصم من السائق ٣٪ (قابلة للتعديل) → **Phase 8 مفكوكة** · السائق يلغي يوم واحد · الأرقام في المحادثة بتترفض · البطايق ٩٠ يوم من الرفع (قابلة للتعديل) · سجل التدقيق سنتين. **فاضل قرارين:** معادلة درجة الثقة (Phase 10) · **مزوّد الرسايل** (push + SMS/واتساب).
81 migration · 72 جدول دومين · 72 موديل · 84 enum · 72 factory · **124 endpoint** · **١٢ أمر مجدول** · جوبين · **1,612 اختبار كلهم خضرا** · **CI على GitHub Actions**.
**المستندات:** **`RAFEEQ_MOBILE_API_GUIDE.md`** (عقد التسليم لفريق الموبايل — إنجليزي، شاشة ← API + شرح كل حقل، وملخص عربي) · `RAFEEQ_SCREEN_API_MAP.md` (داخلي: الناقص والتعارضات) · `DEPLOYMENT.md` (تشغيل ونشر) · `RAFEEQ_PHASE_0_1_DELIVERY.md` (removed 2026-12-02, in git history) (المرحلتين 0 و1).

### 🔄 تعديل الخطة — 2026-09-25 (بقرار المستخدم)

الترتيب الأصلي كان مرحلة-بمرحلة لحد Phase 15. اتغيّر لأن **الدايزين خلص ومستني API**، وفتحنا الـ prototype فعلًا لأول مرة. التفاصيل الكاملة في **`RAFEEQ_SCREEN_API_MAP.md`** (ملف جديد). أهم ٣ نتايج:

1. **المعمار صح والحقول ناقصة.** الشاشات المبنية (٢٧ من ٤٧) شغالة على endpoints موجودة، بس حقول زي التقييم وشارات التوثيق وتجميعات الصفحة الرئيسية مش مطلّعة.
2. 🔴 **مفيش ولا endpoint للأدمن.** `ReviewVerificationAction` و`ReviewDriverApplicationAction` موجودين ومختبَرين، ومحدش بينادي عليهم غير الاختبارات. يعني **في الإنتاج محدش يقدر يوثّق راكب ولا يعتمد سائق** — الموبايل واقف عند أول خطوة مهمة، مش لأنه ناقص، لأن نصّه التاني مش موجود. تأجيلها لـ Phase 13 كان **قرار غلط في الترتيب**.
3. 🔴 **تعارض فلوس لازم يُحسم قبل Phase 8:** الـ Bible وقيد `CHECK` في `bookings` بيقولوا الرسم بيتخصم من سعر السائق (`price = fee + driver_amount`)، وشاشتين في الـ prototype بيقولوا السائق يقبض الكامل والرسم يتضاف على الراكب. والرقم كمان متعارض (10% في الشاشة مقابل 3% موثّقة). القسم 8.1 في الخريطة.

**الترتيب الجديد:**

| # | الخطوة | الحالة |
|---|---|---|
| 1 | خريطة شاشة ← API للـ٤٧ شاشة + الـ٩ أقسام | ✅ `RAFEEQ_SCREEN_API_MAP.md` |
| 2 | اختبار بيحمي الخريطة من التعفّن | ✅ `tests/Feature/ScreenApiMapTest.php` (58 اختبار) |
| 3 | أصغر شريحة أدمن: مراجعة التوثيق + اعتماد السائق | ✅ **اتعملت** — 33 اختبار |
| 4 | ترقيع حقول Phases 2–7 من الخريطة (القسم 10-ب) | ✅ **خلصت** — ٨ من ٨ |
| 5 | ~~Phase 8~~ → **Phase 9 (دورة حياة الرحلة)** | 🔨 **شغّالة** — Phase 8 محجوزة بتعارض الفلوس (8.1)، فبدأنا اللي مش محجوز |

**اللي خلص من الترقيع:** `GET /v1/account/stats` (شاشة 21) · `PersonSummary` بالتقييم وشارات التوثيق (12 · 20 · 28) · `pickup-preview` والانعطاف التراكمي على الرحلة كلها (13 · 29) · `waitlist` للسائق (28) · سبب الرفض ونسبة الإنجاز وزمن المراجعة (15) · `flexibility` و`wantsReturnTrip` وتصحيح الميزانية لشهرية (18) · **السعر المقترح العادل** `GET /v1/commutes/{commute}/price-suggestion` (24).

**وآخر بند:** تجميعتين الصفحة الرئيسية — **`GET /v1/home`** و**`GET /v1/driver/home`** (9 · 23). الشاشتين بيبدأوا بكارت واحد لازم يبقى صح **كوحدة**: "رحلتك بعد ٥١ دقيقة، ٢ من ٣ جايين، المقابلة عند بوابة ٢". لو الكارت ده مركّب من خمس ردود على موبايل، ده خمس فرص يظهر نصّه — ووقت القيام من نداء وعدد الحضور من نداء تاني بفارق ثواني يقدروا يتعارضوا، وأول شاشة في التطبيق أسوأ مكان تورّي فيه حد تناقض. ومش paginated بنيّة: كل جزء مقصوص على حجم الشاشة، فراكب عنده ٤٠٠ حجز رده نفس حجم رد اللي عنده تلاتة.

**والباقي بعد الترقيع** محتاج مرحلة جديدة مش ترقيع: `check-in` و`Start trip` والـ wait timer (Phase 9 — دورة حياة الرحلة) · التقييمات (Phase 10) · تفصيل السعر في شاشة 12 (محجوز بتعارض الفلوس).

### شريحة الأدمن — إيه اللي اتعمل (Livewire، قرار D4)

`/admin/verifications` و`/admin/drivers` + دخول بـ MFA إجباري. **المسار الأساسي بقى ماشي من الأول للآخر** لأول مرة: راكب يوثّق → مراجع يوافق → سائق يتعمد → رحلة تتنشر → حجز.

| البند | التفصيل |
|---|---|
| **MFA إجباري** | خطوتين (باسورد ثم TOTP). مفيش مسار بيدخل حد بالباسورد لوحده. `EnsureAdminMfaIsConfirmed` بيفحص على **كل طلب** مش وقت الدخول بس — عشان أي مسار مستقبلي (SSO، إعادة تعيين باسورد، أمر console) ينادي `Auth::login()` مايعديش من غير عامل تاني |
| **منع إعادة استخدام كود TOTP** | عمود `mfa_last_used_timestamp` جديد. من غيره الكود يفضل صالح طول خطوته (٣٠ ثانية) + النافذة على الجهتين — والوعد الأساسي للـ TOTP إن الكود يُستخدم مرة واحدة |
| **٦ أدوار بصلاحيات في الكود** | `AdminRole::permissions()` هي المرجع، و`SyncAdminRolesAction` بيكتبها في جداول Spatie. صلاحيات مش فحص أدوار، و**الشوف والقرار وفتح المستند تلات صلاحيات منفصلة**: الدعم يشوف الطابور ماشي ومايفتحش بطاقة ومايقررش |
| **سجل تدقيق على كل قرار** | `AdminActionLog` كاتب واحد، والأفعال الحساسة **بترفض تتسجل من غير سبب** — صف بيقول إن مراجع اتخذ قرار ومش بيقول ليه أسوأ من مفيش صف |
| **تفاصيل أمنية** | مقارنة الباسورد بتشتغل حتى لو الإيميل مش موجود (مايبقاش oracle لإيميلات الفريق) · نفس الرسالة للباسورد الغلط والكود الغلط · throttle بالإيميل **و**بالـ IP · تجديد الجلسة عند تغيير الصلاحية (session fixation) · مهلة خمول ٣٠ دقيقة |
| **أمر `admin:create`** | console بس — مفيش endpoint ولا صفحة تعمل أدمن. الباسورد بيُطلب مخفي مش كـ argument (الـ arguments بتدخل history و`ps`)، و`uncompromised()` بيرفض باسورد موجود في تسريبات معروفة |

**باجات حقيقية اتكشفت وأنا بأبني الشريحة دي:**

1. 🔴 **`sha256($ip)` مكان ما بيحمي حاجة.** IPv4 مساحته 2^32، فالمساحة كلها تتعدّ وتتطابق في ثواني — يعني "الهاش" كان ترميز عكسي بخطوات زيادة. بقى `hash_hmac` بمفتاح التطبيق، فجدول جاهز مايفيدش من غير سرقة `APP_KEY` كمان.
2. 🔴 **الـ factory كان بيولّد سر TOTP بـ hex مش base32** — يعني مفيش كود صحيح كان هيتحقق أبدًا، وأول أدمن حقيقي من الـ factory ده ماكانش هيقدر يدخل.
3. 🔴 **زائر مش مسجّل على أي صفحة داشبورد كان بياخد 500** مش تحويل لصفحة الدخول: تحويل Laravel الافتراضي بيروح لـ route اسمه `login` وإحنا اسمه `admin.login`. أول حاجة كان الزائر هيشوفها.
4. 🟠 **`DomainException` مالهاش عرض على الويب** — بتتحول لظرف الـ API بواسطة `ApiExceptionHandler` اللي عمره ما بيشتغل لطلب ويب، فرمْيها جوّه Livewire كان بيطلع 500 مكان 404.
5. 🟠 **`forgetGuards()` في `TestCase` كان بيرمي مستخدم `actingAs()`** — التوكن في الهيدر بيتقرا تاني كل طلب (وده المقصود)، بس مستخدم الجلسة في الإنتاج بيتنقل بالكوكي فالمفروض يعيش. الاختبار كان يبان كأنه فحص صلاحيات مكسور.
6. 🟠 **مهلة الجلسة كانت بتستخدم `time()`** — Carbon مابيأثرش عليها، فالمهلة كانت **مستحيلة الاختبار** ومختلفة عن باقي المشروع اللي بيقرا الوقت من `now()`.
7. 🟠 **`user_verifications` مالهاش `submitted_at`** — الطابور مرتّب بالأقدم أولًا وبيعرض "مستني ٣ ساعات"، والاتنين وعد مش زينة. `updated_at` كان هيبوّظهم بأول كتابة تلمس الصف، فالأقدم ينزل في الطابور — باج عدالة شكله مفيش حاجة.
8. 🟠 **`reject()` في `ReviewVerificationAction` كان بيحط `action_needed`** — اسم بيوحي بحاجة والكود بيعمل غيرها. بقى `requestMoreInfo()`، وده كمان اسم الزرار في الـ prototype ("Ask info").

**قرار: مفيش رفض نهائي للتوثيق.** الحالة النهائية بتتوصل بنفاد المحاولات (`max_submission_attempts`) — قاعدة الشخص يقدر يشوفها جاية — مش بمراجع بيقفل الباب بكليك. والتزوير الواضح بيتعامل معاه بـ**إيقاف الحساب**، وهي أداة تانية وأصدق والفصل 12 بيسردها فعلًا. عشان كده `VerificationStatus::Rejected` فاضلة من غير استخدام.

**تعريف "المرحلة خلصت" اتغيّر:** مش كفاية الاختبارات تبقى خضرا — لازم **شاشات المرحلة تُقرا من الـ prototype وحقولها تتغطى حقل بحقل**، وصفوفها في الخريطة تتحدّث. ده اللي بيمنع تكرار اللي حصل في §23 من الـ ERD: مراجعة صح على الجداول وبايتة على الـ endpoints.

**قرار اتحسم:** تعارض قائمة الانتظار — **الشاشة هي اللي تتغيّر**، السائقة تقرر مين يركب (الخريطة، القسم 8.2).

### ✅ خلصنا
- قراءة وفهم المخطط الكامل (Master Plan + Engineering Bible + ERD)
- اعتماد خطة التنفيذ: Phase 0 (الأساسات) ثم Phase 1 (الداتابيز الكاملة)
- Phase 0 كاملة (تفاصيل في القسم 1 تحت)
- Phase 1 / مجموعة ① الهوية والجلسات — كاملة: 9 migrations + 9 models + 14 enum + 9 factories + 70 اختبار
- Phase 1 / مجموعة ② الأدمن + التوثيق والثقة — كاملة: 4 migrations + 4 models + 8 enum + 4 factories + 13 اختبار إضافي (المجموع التراكمي 83 اختبار خضرا)
  - إضافة `admin` guard + `admin_users` provider في `config/auth.php` (لازمة لـ Spatie Permission تعرف الـ guard الصحيح لـ AdminUser)
- Phase 1 / مجموعة ③ السائق والمركبة — كاملة: 4 migrations + 4 models + 4 enum + 4 factories + 16 اختبار إضافي (المجموع 99 اختبار خضرا)
  - `IsAppendOnly` trait جديد في `app/Domains/Shared/Concerns/` — بيتحقق من الحماية بمنع UPDATE/DELETE على `verification_logs` (وهيتستخدم في جداول append-only تانية لاحقًا)
  - فخ حقيقي اتكتشف وانحل: `Attribute::set()` اللي بيرجّع أكتر من مفتاح بيتجاهل الـ cast بتاع كل عمود (تفاصيل في المعيار #19 فوق) — كان هيسبب تخزين الرقم القومي/الرخصة **من غير تشفير فعلي**
- Phase 1 / مجموعة ④ الجغرافيا والمسارات — كاملة: 5 migrations (places, user_places.place_id FK المؤجّلة, corridors, corridor_stats, route_cache) + 4 models + 2 enum + 4 factories + 8 اختبار إضافي (المجموع 107 اختبار خضرا)
  - فخ تاني اتكتشف: `RouteCache` بيتخمّن Eloquent اسم جدوله بصيغة الجمع (`route_caches`) لكن اسمه في الـ ERD مفرد (`route_cache`) — لازم `protected $table` صريح (تفاصيل في المعيار #21)
- Phase 1 / مجموعة ⑤ عروض التنقّل والرحلات المجدولة — كاملة: 5 migrations (commute_offers, commute_locations, commute_schedules, commute_rules, scheduled_trips) + 5 models + 8 enum + 5 factories + `DepartureTimeCalculator` + 10 اختبار إضافي (المجموع 117 اختبار خضرا)
  - أول اختبار DST كامل اتعمل وعدّى: التحويل الصيفي/الشتوي في مصر (24 أبريل / 30 أكتوبر 2026) بيدّي نفس الساعة المحلية 07:05 دايمًا، بأوفست UTC مختلف — تأكدنا كمان إن tzdata بتاعة PHP في البيئة دي محدّثة وعارفة قانون 2023 المصري
  - قيد `CHECK (seats_taken <= seats_total)` اتضاف بـ `DB::statement()` (Laravel من غير fluent helper للـ CHECK) واتأكدنا إنه شغال فعليًا
- Phase 1 / مجموعة ⑥ المجموعات (جزء 1) — كاملة: commute_groups, group_members + 2 model + 3 enum + 2 factory + 4 اختبار إضافي (المجموع 121 اختبار خضرا)
- Phase 1 / مجموعة ⑦ الطلب والمطابقة — كاملة: commute_demands (🔒 سري)، saved_searches، match_scores، match_notifications + 4 models + 1 enum + 4 factories + 6 اختبار إضافي (المجموع 126 اختبار خضرا)
  - `commute_demands` اتعمل بتعليق واضح إنه ممنوع أي endpoint (من Phase 6) يرجّعه للسائقين — مفيش endpoints لسه نختبرهم، الاختبار الفعلي هيتضاف مع أول search controller
- Phase 1 / مجموعة ⑧ الطلبات والحجوزات — كاملة: seat_requests (partial-unique للطلبات النشطة)، pickup_point_requests، bookings (+ CHECK للتوزيع المالي)، booking_events (append-only) + 4 models + 8 enum + 4 factories + 9 اختبار إضافي (المجموع 135 اختبار خضرا)
- Phase 1 / مجموعة ⑨ المجموعات (جزء 2) — كاملة: group_attendance, group_absences (+ CHECK لمدى التاريخ) + 2 model + 1 enum + 2 factory + 5 اختبار إضافي (المجموع 140 اختبار خضرا)
  - رجعنا لـ migration مجموعة ⑤ (`commute_schedules`) وضفنا قيد `CHECK(end_date >= start_date)` كان ناقص من ERD §20 #17
  - فخ الجمع الشاذ تكرر: `GroupAttendance` -> Eloquent خمّن `group_attendances` بس الاسم في الـ ERD مفرد `group_attendance` — هيتكرر مع `Attendance` (بدون group_) في مجموعة ⑪ الجاية، لازم أتذكره
- Phase 1 / مجموعة ⑩ الفلوس — كاملة (أكبر مجموعة): payment_methods، payments (+ CHECK للتوزيع + idempotency_key)، payment_webhooks (replay guard)، driver_fee_ledger (append-only + نفس فخ الجمع الشاذ)، driver_balances، payouts، refunds + 7 models + 7 enum + 7 factories + 12 اختبار إضافي (المجموع 152 اختبار خضرا)

- Phase 1 / مجموعة ⑪ الرحلة الحية — كاملة: trip_sessions، attendance (مفرد، الفخ المتوقع فعلاً حصل)، trip_locations (append-only, من غير updated_at)، trip_wait_timers + 4 models + 4 enum + 4 factories + 10 اختبار إضافي (المجموع 162 اختبار خضرا)
  - وضّحنا الفرق بين `group_attendance` (حضور مُعلَن مسبقًا) و`attendance` (حضور فعلي بيحدد الفاتورة) في الاختبارات كمان مش بس التعليقات

- Phase 1 / مجموعة ⑫ التقييم والثقة — كاملة: ratings (double-blind + CHECK للنجوم 1-5)، rating_tags، review_reports + 3 models + 3 enum + 3 factories + 7 اختبار إضافي (المجموع 169 اختبار خضرا)
  - `scopeVisible()` على `Rating` — عمدًا مش global scope، لأن المستخدم لازم يفضل يشوف تقييمه هو نفسه اللي بعته — التوثيق في الموديل نفسه يوضح الفرق
  - سمّينا الـ enum `RatingTagValue` مش `RatingTag` عشان يتفادى تعارض الاسم مع موديل `RatingTag` (جدول rating_tags)

- Phase 1 / مجموعة ⑬ الأمان — كاملة (8 جداول): emergency_contacts، live_shares (توكن غير قابل للتخمين)، safety_events (`PreventsDeletion` جديد)، sos_events، incidents، incident_evidence، blocked_users (فحص باتجاهين)، escort_windows + 9 models + 5 enum + 8 factories + 17 اختبار إضافي (المجموع 186 اختبار خضرا)
  - trait جديد `PreventsDeletion` — أخف من `IsAppendOnly`، للجداول اللي "مايتحذفوش" بس بتتحدّث عاديًا
  - فخ اتصلح: `SosEvent::responseSeconds()` كان بيرجّع سالب بسبب اتجاه `diffInSeconds` في Carbon الحديث (معيار #23 فوق)

- Phase 1 / مجموعة ⑭ التواصل + الأدمن + التحليلات — كاملة (11 جدول، آخر مجموعة): notifications (بيغطّي/يستبدل `notifications()` الافتراضية بتاعة Notifiable عمدًا — شرح في الموديل)، notification_preferences، conversations، messages، admin_actions (append-only)، support_tickets، platform_settings (مع كاش + invalidation)، feature_flags (rollout % deterministic)، analytics_events، recommendation_cache، demand_heatmap_cells + 11 model + 4 enum + 11 factory + 17 اختبار إضافي (المجموع 207 اختبار خضرا)
- **DatabaseSeeder الكامل** — سيناريو نور (سائقة معتمدة + عربية + عرض منشور + مجموعة) ومريم (راكبة موثّقة + حجز trial مؤكّد) + كورريدور الرحاب-سمارت فيلدج + 24 مستخدم في طابور التوثيق + حالة أمان مفتوحة. `migrate:fresh --seed` بيشتغل نضيف من الصفر.
  - فخ أخير اتكتشف من الـ seeder نفسه: `DriverProfile::vehicles()` و`activeVehicle()` كانوا من غير FK صريح، فـ Eloquent كان بيخمّن `driver_profile_user_id` (غلط) بدل `driver_profile_id` لأن الـ PK بتاع DriverProfile مش `id` — راجع المعيار #24 فوق. الاختبارات القديمة ماكانتش لاقفاه لأنها كانت بتستخدم اتجاه العلاقة العكسي بس (`belongsTo`)
  - جرّبنا اختبار concurrency حقيقي (اتصالين PDO منفصلين يتسابقوا على نفس القفل) لكنه اتعارض مع إن `RefreshDatabase` بيلف كل اختبار في transaction مش متعمول له commit — التفاصيل والقرار موثّقين، والاختبار الفعلي هيتأجل لـ Phase 7 لما `ApproveSeatRequest` Action الحقيقي يتكتب

### ⬜ مؤجّلة عمدًا (مش جزء من Phase 0/1)
- Docker compose / GitHub Actions CI — هتتضاف لو اتطلبت أو في Phase 15
- PHPStan level 8 — عطلان في بيئة التطوير الحالية (PHP 8.5.7 + phpstan 2.2.14 بيقع من غير أي رسالة خطأ حتى مع ملف واحد وlevel 0). Pint شغال وسليم كبديل مؤقت لمراجعة الأسلوب
- اختبار concurrency حقيقي على مستوى قاعدة البيانات (10 موافقات متزامنة → واحدة بس تنجح) — محتاج `ApproveSeatRequest` Action من Phase 7

### 🔍 Code Review بعد اكتمال Phase 1 (2026-09-19)
اتعمل فحص آلي على الـ 71 موديل. **3 مشاكل حقيقية اتكشفت واتصلحت:**
1. 🔴 `RecommendationCache` كان بيشاور على جدول مش موجود (`recommendation_caches`) — الموديل كان هيقع أول استخدام. اتصلح + **اتضاف `ModelFactorySmokeTest` بيغطي الـ 71 موديل كلهم** (الـ 8 موديلات اللي ماكانش عليها أي اختبار هي السبب إن الباج عاش)
2. 🔴 `UserVerification.status` و`Attendance.status/confirmed_by/gps_corroborated` كانوا mass-assignable — ثغرة "المستخدم يعتمد توثيق نفسه" و"يأكد حضوره بنفسه" (والحضور بيشغّل الفاتورة، D18). اتشالوا من `fillable`
3. 🟠 `phone_e164` و`full_name` كانوا بيتسربوا في أي serialization افتراضي (فخ #21 + وعد المنتج). بقوا مخفيين افتراضيًا مع `makeVisible()` صريح للملف الشخصي + **`PrivacyGuaranteesTest` جديد**

**كمان:** 4 أعمدة enum ماكانش عليها cast اتصلحت. **اتفحص وطلع سليم:** كل الـ FK عليها indexes · مفيش fillable/cast/hidden على عمود مش موجود · مفيش اسم جدول غلط تاني · مفيش علاقة تانية بمفتاح مخمّن غلط.

### 🔍 Code Review تاني (مراجعة خارجية على طبقة الـ HTTP والـ casts)
**5 مشاكل حقيقية اتصلحت** (تفاصيلها في المعايير #25–#29):
1. 🟠 **`SpatialPoint`** — المدخل كـ array كان بيرجّع `null` لحد ما تعمل `fresh()`. اتصلح جذريًا بكتابة WKB blob بدل `Expression`
2. 🟠 **ترويسات مفقودة** — 429 كان بيفقد `Retry-After`، و405 بيفقد `Allow`
3. 🟠 **`abort(400)` كان بيرجع `SERVER_ERROR`** مع status 400 — العميل هيفتكرها قابلة لإعادة المحاولة
4. 🟠 **`admin_users` من غير `remember_token`** — `logout()` على الـ admin guard كان هيرمي استثناء
5. 🟠 **`PlatformSetting::value()`** كانت بتخزّن الـ default بتاع أول مستدعي للأبد
6. 🟢 **`email` و`date_of_birth`** اتضافوا للمخفيين + **`AuthorizationException` callback ميت** اتشال (Laravel بيحوّله لـ 403 قبل الـ callbacks)

**نتيجة مهمة — ملاحظة اتحققت وطلعت غير دقيقة:** المراجعة قالت إن `abort($response)`/Precognition بيتحولوا لـ 500. **مش صح** — `Route::run()` بيمسك `HttpResponseException` بنفسه، فهي عمرها ما بتوصل للـ handler من داخل route action (اتأكدنا بـ probe فعلي + كود الإطار). **بس** لو اترمت من **middleware** فهي بتوصل فعلاً وبتتحول لـ 500 — فالحماية اتضافت والاختبار بيغطي المسار الصح ده (اتأكدنا إنه بيفشل من غير الحماية).

---

## Phase 2 — المصادقة والهوية ✅ (2026-09-20)

**المصدر:** `book/RAFEEQ_Chapter_02_Detailed_Authentication_Story.md` (1697 سطر، اتقرا كامل قبل أي كود).

### نقاط الـ API (11)

| الطريقة | المسار | الوصول | الفصل |
|---|---|---|---|
| POST | `/v1/auth/otp/request` | عام | §23.1 |
| POST | `/v1/auth/otp/verify` | عام | §23.2 |
| POST | `/v1/auth/session/refresh` | عام (الـ refresh token هو الاعتماد) | §23.3 |
| GET | `/v1/auth/me` | مسجّل دخول (حتى لو موقوف) | §3 |
| POST | `/v1/auth/logout` | مسجّل دخول (حتى لو موقوف) | §23.4 |
| GET | `/v1/account/devices` | مسجّل دخول (حتى لو موقوف) | §21 |
| DELETE | `/v1/account/devices/{id}/session` | مسجّل دخول (حتى لو موقوف) | §23.5 |
| PATCH | `/v1/account/devices/current/security` | مسجّل دخول | §15/§16 |
| GET · POST | `/v1/account/consents` | مسجّل دخول | §27 |
| PUT | `/v1/account/profile/basic` | نشِط (غير موقوف) | §17 |

**ثلاث طبقات وصول** موثّقة في `routes/api.php`: عام · مسجّل دخول · نشِط. المسارات اللي بيحتاجها الموقوف (يشوف حالته، يخرج، يلغي جهاز مسروق) عمدًا **برّه** طبقة `account.active` — عشان ما نحبسش حد من غير طريق للاستئناف (سيناريو H).

### القرارات الحاسمة

| # | القرار | السبب |
|---|---|---|
| 30 | **طول الـ PIN = 4** (الكتاب بيقول 6) | `RAFEEQ_MASTER_PLAN.md` §13 حسم التعارض لصالح الـ prototype. وهامشي هندسيًا: الـ PIN محلي بالكامل، السيرفر بيخزن `devices.has_local_pin` (boolean) بس. الـ **OTP** 6 أرقام (رقم تاني متسق بين المصدرين) |
| 31 | **`OtpSender` interface + `LogOtpSender`** | مزوّد الـ SMS لسه سؤال مفتوح (§19 سؤال 2). التبديل = كلاس واحد + سطر config. `LogOtpSender` **بيرمي exception في production** عشان النشر من غير مزوّد حقيقي يفشل بصوت عالي مش بصمت |
| 32 | **`users.gender` و`registered_role` بقوا nullable + CHECK constraint** | الـ flow الموثّق بينشئ الصف عند تحقق الـ OTP، والحقلين بيتجمّعوا بعدين (§17 + Bible §1.3/§1.5 + الفصل §20.1 بيعلّم gender بـ "Policy-based"). **رفضنا القيمة الافتراضية الوهمية**: `prefer_not_to_say` إجابة حقيقية، فست نصّ مسجّلة كانت هتتستبعد صامتًا من مطابقة النساء. الـ CHECK بيمنع `profile_status='basic_complete'` طول ما أي حقل هوية فاضي |
| 33 | **الـ access token اسمه = `auth_session.id`** | عشان `revoke()` تقدر تمسح التوكن الفعلي كمان مش بس تعلّم الصف — من غير كده التوكن المسروق بيفضل شغال 15 دقيقة كاملة بعد الإلغاء (سيناريو G) |
| 34 | **`Rotated` و`Superseded`** اتضافوا لـ `SessionRevocationReason` | لازم نفرّق بين توكن **متدوّر** (استخدامه تاني = سرقة → إلغاء العيلة كلها) وتوكن **مسجّل خروجه** (عميل قديم بس → إلغاء فردي). من غير التفرقة دي إما نكذب في سجل التدقيق أو نعمل تسجيل خروج جماعي على سباق عادي |
| 35 | **`Model::forgetGuards()` في `TestCase::call()`** | Laravel مش بيصفّر الـ guards بين الطلبات جوّه نفس الاختبار، و`RequestGuard` (وهو `auth:sanctum`) بيحفظ اليوزر اللي حلّه. يعني اختبار "الخروج بيقفل الوصول" كان بيعدّي لسبب غلط. ده بيرجّع سلوك الإنتاج (كل طلب بيبوّت app جديد) مش بيلتف حواليه |

### الضمانات الأمنية المُختبَرة

- **منع الاستعلام عن الحسابات (سيناريو D):** `otp/request` **عمره ما بيلمس جدول `users`** — مفيش branch أصلاً يقدر يفرّق. اختبار بيقارن الرد على رقم له حساب ورقم مالوش: نفس الـ status، نفس المفاتيح، نفس القيم كلها ما عدا اللي مشتقة من الرقم اللي المستخدم كتبه بنفسه
- **الـ OTP:** `random_int` (CSPRNG) → `Hash::make` → مفيش plaintext في الرد ولا الداتابيز ولا أي لوج. استعمال واحد فقط (بـ update شرطي ذرّي عشان السباق) · مربوط بالغرض · الإصدار الجديد بيقتل القديم فورًا (سيناريو E)
- **الـ rate limiting على 3 محاور:** الرقم (5/ساعة) · الـ IP (20/ساعة) · التحقق من نفس الـ challenge (10/دقيقة) — كلها بترجّع `Retry-After`
- **`refresh` rotation + كشف إعادة الاستخدام:** sha256 بس في الداتابيز · أي استخدام تاني لتوكن متدوّر → **إلغاء الـ `token_family_id` كله** + `security_event` بـ `risk_level: high` (RFC 9700 §4.14.2)
- **`SecurityLog` بيغسل الـ metadata:** أي مفتاح اسمه `code`/`otp`/`pin`/`token`/... بيتحوّل لـ `[redacted]`، والأرقام بتتخزن مقنّعة (`*********5678`)، والـ IP بـ sha256
- **IDOR:** جهاز حد تاني بيرجّع **404 مش 403** — 403 كان هيأكد إن الـ id موجود
- **`gender`** غير موجود في أي خرج، واختبار بيفحص الـ payload كله كـ string مش بس المفاتيح

### الملفات

```
app/Domains/Identity/
  Actions/       RequestOtp · VerifyOtp · AuthenticateWithOtp · RegisterDevice ·
                 IssueSession · RefreshSession · RevokeSession · RecordConsent ·
                 CompleteBasicProfile
  Contracts/     OtpSender
  Enums/         +AccountState · NextStep · SecurityEventType (المجموع 80)
  Support/       AuthSettings · LaunchRouter · SecurityLog · ConsentRegistry ·
                 CurrentSession · LogOtpSender · DeviceIdentity ·
                 IssuedSession · AuthenticationResult
app/Domains/Shared/Exceptions/DomainException.php
app/Http/  Controllers/Api/V1/{Auth,Account} · Requests/{Auth,Account} ·
           Resources/{User,Device,Session,Authentication} ·
           Middleware/{EnsureAccountIsActive,EnsureProfileIsComplete}
config/rafeeq.php          كل رقم إعداد (OTP · session · profile · legal)
database/migrations/2026_09_20_090000_relax_users_profile_columns_*.php
tests/Feature/{Auth,Account}/   71 اختبار جديد
tests/Support/FakeOtpSender.php
```

### باجات حقيقية اتكشفت أثناء التنفيذ

1. 🔴 **سلسلة الـ resend ماكانتش بترجع تتصفّر** — `activeChallengeFor` كان بيدوّر على `status = pending` بس، ومفيش حاجة بتقلب الصف لـ `expired` لما وقته يخلص. يعني اللي يطلب 4 أكواد ومايتحققش **كان هيتقفل عليه للأبد**، والحد الساعي ماكانش هيوصل له أصلاً. اتصلح بشرط `expires_at > now()`
2. 🔴 **`User::create()` مش بيقرا الـ defaults بتاعة الداتابيز** — `account_status` رجع `null` وكسر أول رد تسجيل بـ 500. اتصلح بـ `refresh()` بعد الإنشاء
3. 🟠 **`*/` جوّه docblock** (في `lang/*/errors`) كانت بتقفل التعليق بدري وتكسر الملف — اتلقطت من الـ linter
4. 🟠 **التحدي المقفول (`Blocked`) كان بيرجّع `AUTH_OTP_INVALID`** بدل `AUTH_OTP_MAX_ATTEMPTS` — العميل ما كانش هيعرف إنه لازم يطلب كود جديد
5. 🟠 **`getPreferredLanguage()` مش بيفرّق بين "طابق" و"مطابقش"** — بيرجّع أول لغة في القايمة اللي بعتها له لما مفيش تطابق، فـ `Accept-Language: fr` كان بيتقري كأنه طلب عربي. اتصلح بمسح يدوي لـ `getLanguages()` بترتيب أفضلية العميل نفسه (لازم عشان الرجوع للغة المخزّنة يبقى قابل للوصول أصلاً)

### التوطين (ar/en)
`SetLocaleFromHeader` بقى بيكمّل الوعد اللي كان مكتوب في تعليقه: `Accept-Language` بيكسب لو بيطلب لغة إحنا بنتكلمها، وإلا `users.preferred_language` للمسجّل دخوله، وإلا العربي. كل أكواد الأخطاء الجديدة (15 كود) ورسايل التحقق مترجمة في `lang/ar` و`lang/en`.
**ملاحظة للاختبارات:** `Request::create()` بتاعة Symfony بتحقن `Accept-Language: en-us` افتراضيًا، فمفيش اختبار يقدر يبعت "من غير هيدر" — بنستخدم `fr` كبديل لنفس نقطة القرار.

### ⬜ مؤجّل من Phase 2 (موثّق مش مسكوت عنه)

- **مزوّد SMS حقيقي** — السؤال المفتوح رقم 2. الـ seam جاهز (`OtpSender`)
- **تغيير رقم الموبايل (سيناريو F)** — الفصل نفسه بيقول إنها ميزة أمان حساب مش تعديل بروفايل، ومحتاجة purpose `phone_change` بـ endpoint خاص لمستخدم مسجّل دخوله. مؤجّلة للمرحلة اللي فيها إعدادات الحساب
- **رفع صورة البروفايل + تجريد الـ metadata** — محتاج طبقة التخزين S3 (قرار D7)، مؤجّل للمرحلة اللي فيها الملفات
- **إشعار أمان عند إلغاء جهاز** — `security_event` بيتكتب، لكن الإشعار الفعلي محتاج طبقة الإشعارات
- **الحد الأدنى للسن = 18 — افتراض مش قرار موثّق.** الفصل بيطلب حد أدنى من غير ما يحدد رقم، ولا الخطة ولا الـ Bible فيهم رقم. اخترنا 18 (سن الرشد + الحد الأدنى لرخصة القيادة في مصر). **محتاج تأكيد من المنتج/القانوني** — بس مش بيوقف حاجة، لأنه قابل للتعديل من `platform_settings` (تحت)

### الأرقام القابلة للتعديل وقت التشغيل (معيار #11)

بقرار المستخدم (2026-09-23): أي رقم سياسة زي الحد الأدنى للسن لازم يتعدّل من الـ **settings** مش من الكود، والداشبورد هتعدّله لما نوصل لمرحلتها.

كل رقم بيمرّ من `platform_settings` → لو مفيش صف، الافتراضي من `config/rafeeq.php`. **ممنوع أي Action أو Request أو Resource يقرا `config('rafeeq...')` مباشرة** — لازم عبر accessor:

| الـ accessor | بيغطّي |
|---|---|
| `Identity\Support\AuthSettings` | طول الـ OTP · عمره · مهلة إعادة الإرسال · حد المحاولات وإعادة الإرسال · عمر الـ access/refresh token · طول الـ PIN · حدود الـ rate limiting الثلاثة |
| `Identity\Support\ProfileSettings` | الحد الأدنى للسن · أدنى وأقصى طول للاسم |
| `Identity\Support\ConsentRegistry` | إصدارات الشروط وسياسة الخصوصية |

**استثناء واحد معلّم `DEPLOY-ONLY`:** `auth.otp.driver` (مزوّد الـ SMS). ده توصيل بنية تحتية مش سياسة — خطأ كتابة فيه من داشبورد كان هيوقّف المصادقة على الكل، ومش زي رقم السياسة مش ممكن تتحقق منه بالنظر. `RuntimeTunableSettingsTest` فيه اختبار بيثبت إن صف `platform_settings` عليه **مالوش أي تأثير**.

**سقوف مهمة:** أي إعداد بيحدّد طول عمود، عرض العمود هو السقف الحقيقي (`users.full_name` = varchar(100)، `users.public_first_name` = varchar(50)). موثّقة inline في `config/rafeeq.php`. عشان كده `public_first_name` بيتقص على 50 كـ literal مش كإعداد — لو بقى قابل للتعديل كان ممكن حد يظبّطه على قيمة بتقطع الكتابة.

**اختبار:** `tests/Feature/Account/RuntimeTunableSettingsTest.php` (11 اختبار) — بيثبت إن تغيير صف بيغيّر السلوك فعلاً على الـ endpoints، مش بس قيمة الـ accessor. الوعد ده مش حقيقي إلا لو مُختبَر: accessor بيفضل يقرا `config` بالسر كان هيبان مطابق تمامًا من برّه.

**تبعية على مرحلة الداشبورد (⑭):** الداشبورد محتاجة كتالوج بالمفاتيح القابلة للتعديل (المفتاح · النوع · الافتراضي · الوصف · السقف). مش اتعمل دلوقتي عمدًا — بيتعمل مع الشاشة نفسها عشان ما نبنيش تجريد لواجهة لسه ما اتحددتش.

### تسليم OpenAPI للفريق الخارجي ✅ (2026-09-23)

الخطة §15.4/§18 بتحسب الـ OpenAPI + staging تسليم مستحق **من نهاية Phase 2** مش بعدين. Scramble كان مثبّت من Phase 0 بس من غير ضبط.

| | |
|---|---|
| `config/scramble.php` | عنوان · إصدار · servers (Local + Staging) · وصف بيشرح الـ envelope والتوطين وقاعدة الـ refresh · شاشة الـ docs محمية بـ `RestrictedDocsAccess` (local بس) |
| `BearerTokenSecurity` | بيشتق متطلّب المصادقة **من الـ middleware بتاع المسار** — المصدر الوحيد اللي ما يقدرش يبعد عن الحقيقة. المسارات العامة بتتعلّم `security: []` صراحة |
| `DescribeErrorResponses` | operation transformer: بيصلّح `meta` + بيضيف ردود الأخطاء |
| `#[ApiErrors(...)]` | attribute على كل controller method بيعلن أخطاء الـ endpoint. **32 رد خطأ موصوف** على 11 endpoint |
| `composer openapi` | أمر واحد يولّد المستند (`storage/app/openapi.json`، مش في git — مُشتَق) |
| `OpenApiDocumentTest` | **10 اختبارات** بتحمي العقد |

**ليه الأخطاء معلَنة (attribute) مش مُستنتَجة:** كل رفض في النظام ده `DomainException` بيترمي جوّه طبقة الـ Action — عمره ما يظهر في return type. أي تخمين ساكن هيبقى غلط أو واسع لدرجة ما يفيدش. الـ attribute يخلّي العقد قرار مقصود، و`OpenApiDocumentTest` بيمنعه من التعفّن: لو Action رمى كود جديد ومحدش وثّقه، الاختبار بيفشل ويسمّي الكود.

**الأخطاء العامة مُشتَقة مش معلَنة:** 422 لو فيه FormRequest · 401 لو `auth:sanctum` · 403 لو `account.active` · 500 دايمًا. دي حقايق عن المسار، مش تخمين.

#### باجات حقيقية اتكشفت وهي بتتعمل

1. 🔴 **`purpose` و`preferredLanguage` ماكانش عليهم قاعدة `string` أصلاً** — `Rule::in` لوحدها بتحدد القيم المسموحة بس مش النوع، فالحقلين كانوا **بلا نوع مُعلَن** في التحقق نفسه مش بس في التوثيق. و`purpose` بقى `Rule::enum(OtpPurpose::class)->only([...])` — كده إضافة case جديدة للـ enum ما تقدرش توسّع اللي الطلب المجهول يقدر يطلبه بالسكوت
2. 🔴 **Scramble بينشر التعليقات الداخلية كوصف الحقول في العقد** — الفريق الخارجي كان هيقرا "pitfall #31" و"filter-then-map". التعليق فوق أي قاعدة تحقق **هو توثيق API**، فاتكتب للجمهور ده، وملاحظات الصيانة اتنقلت لـ docblock الكلاس. القاعدة دي معيار #38 تحت
3. 🟠 **`--fail-on-unknown` بيدّي false positive** — بيفحص شجرة النوع الداخلية قبل التطبيع وبيبلّغ عن حقول بتخرج موصوفة صح. مش مستخدم في `composer openapi`؛ بدالُه اختبار بيمشي على **المستند المنشور** نفسه ويفشل على أي عقدة من غير نوع (اتأكدنا إنه بيعضّ فعلاً)
4. ⚠️ **خطأ مني اتصحّح:** وأنا بحاول أرضي الـ flag الكداب، حوّلت `outstandingFor()` من `foreach` لـ `array_map` — وده **كسر** نوع عناصر المصفوفة في العقد المنشور (كان سليم من الأصل). اترجع، والسبب موثّق في الميثود عشان محدش يعيدها كـ"تحسين"

**اختبار `config:cache`:** الحزمة بنفسها بتوصّي تحط `SecurityScheme` **object** في الـ config. ده بيشتغل لحد أول deploy بيعمل `config:cache` وبعدها بيقع، لأن Laravel بيسيريالايز الـ config بـ `var_export` اللي ما بيعرفش يعبّر عن object. عشان كده الـ scheme في كلاس والـ config فيه class string بس — واتأكدنا إن `config:cache` بيعدّي.

---

## Phase 3 — البروفايل والتوثيق ✅ (2026-09-23)

**تصحيح ترقيم:** الفصل 3 من الكتاب (توثيق السائق) هو **Phase 4** مش 3. المرحلة 3 حسب الخطة §869 هي **Verification Centre بالمستويات الأربعة + رفع مستندات آمن + بوابة التوثيق**. الـ Basic profile كان خلص في المرحلة 2.

### المستويات الأربعة

| المستوى | الطريقة | مستندات | مراجعة بشرية |
|---|---|---|---|
| `phone` | OTP | — | ❌ (تلقائي عند أول دخول) |
| `government_id` | مراجعة | البطاقة وجه + ظهر | ✅ |
| `selfie` | مراجعة | سيلفي | ✅ |
| `organization` | نطاق الإيميل | (أو badge لو مفيش نطاق) | ❌ لو النطاق طابق |

`users.trust_level` = عدد المعتمَد (0–4)، بيتحسب من الصفوف نفسها كل مرة مش بـ increment — عدّاد بيتزوّد مرتين أو بيفوت مرة بيسيب رقم غلط للأبد. **مختلف تمامًا** عن `trust_scores.score` (0–100 داخلي، Phase 10 — التقييمات).

### نقاط API (5 جديدة، المجموع 16)

`GET verifications` (المركز) · `POST verifications/{type}/documents` · `POST verifications/{type}/submit` · `POST verifications/organization` · `GET verifications/documents/{document}` (رابط موقّع قصير العمر)

### القرارات الحاسمة

| # | القرار | السبب |
|---|---|---|
| 44 | **ترتيب الرفع: افحص → جرّد الميتاداتا → خزّن** | الفحص بعد إعادة الترميز بيفحص ملف إحنا عملناه — مابيثبتش حاجة عن اللي اترفع. والتخزين قبل الفحص بيحط بايتات مفحوصة في الـ bucket، و"مسحناها بعدين" مش زي "عمرها ما اتخزنت" |
| 45 | **إعادة ترميز الصورة عبر GD** | مش تجميل: صورة البطاقة من موبايل بتحمل إحداثيات GPS في الـ EXIF — غالبًا بيت الشخص، لأن ده المكان اللي بيصوّروا فيه مستنداتهم. تخزينها جنب الرقم القومي بيدّي للمهاجم أكتر من المستند نفسه، والشخص عمره ما وافق على ده. فك الترميز لـ bitmap وإعادة الترميز بتسيب البيكسلات بس |
| 46 | **مسار التخزين مالوش معنى** | اسم عشوائي تحت id المالك — مش نوع المستند ولا اسم الشخص ولا اسم الملف الأصلي. سرد الـ bucket مابيكشفش حاجة، والمسار المسرّب مايتعدّلش لتخمين الجار |
| 47 | **العمود المولّد الفريد والكود اللي بيفحصه = بيان واحد لقاعدة واحدة** | لو `assertNoDuplicate…()` بتحسب حالات معيّنة، لازم العمود المولّد يشوف **نفس القائمة بالحرف**. أول ما يختلفوا، الـ index بيرفض حاجة الكود لسه موافق عليها، والمستخدم بياخد **500 مش رفض مفهوم** — لأن القيد بيضرب بعد ما الكود قال "تمام". حصل فعلاً في `bookings` (Phase 7، باج #2). أي تضييق للقيد لازم يعدّل الاتنين في نفس الـ commit، والتعليق في كل واحد يشاور على التاني |
| 48 | **اللي المايجريشن بتقول "إحنا بنحسبه" مايبقاش `#[Fillable]`** | أي عمود موصوف إنه "محسوب عندنا، مش من المستخدم" (زي `added_minutes`, `added_km`) أو إنه رد الطرف التاني (زي `alternative_place_id`, `status`) لازم يتحدّد بإسناد صريح في الـ Action، مش عبر `fill()`. التعليق في الـ migration نيّة؛ استبعاده من `#[Fillable]` هو اللي بينفّذها. حصل فعلاً في `pickup_point_requests` (Phase 7، باج #3): راكب كان يقدر يعلن انعطاف 0.1 دقيقة ويعدّي فحص `max_detour_minutes` بتاع السائق |
| 44 | **presigned أو route موقّع = **إعداد صريح** مش استنتاج قدرة الـ disk** | `Storage::fake()` بتخلّي **أي** disk يدّعي إنه بيدعم presigned URLs — يعني فحص القدرة بياخد مسار مختلف تحت الاختبار عن الإنتاج، وده أسوأ مكان يحصل فيه الاختلاف لأن للمسارين خصائص أمان مختلفة |
| 45 | **404 مش 403 لمستند حد تاني** | 403 بيأكد إن الـ id موجود |
| 46 | **رفض = `action_needed` مش `rejected`** | الشخص يقدر يصلّح ويعيد، والمركز بيوريها صف فيه إجراء مش طريق مسدود. والسبب **إجباري** ومكتوب للشخص (الفصل 3 §10) |
| 47 | **`OrgType::School` اتضاف** | الـ ERD بيسمح `organizations.type = school` لكن `users.org_type` كان work/university بس — يعني عضو مدرسة مش ممكن يتسجّل نوعه. البدائل أسوأ: تحويله لـ university بيسجّل حاجة غير صحيحة عن شخص حقيقي، وسيبه null بيخلط "مش متجاوب" بـ"متجاوب ومالقيناش كلمة" |

### باجات حقيقية اتكشفت

1. 🔴 **المركز كان بيبلّغ الطريقة الافتراضية للمستوى مش اللي حصلت فعلًا** — مستوى اتوثّق بنطاق الإيميل كان بيظهر `badge_review`. المركز بيوصف **الحساب ده** مش الحالة العامة
2. 🔴 **3 حقول جديدة كانت خارجة للفريق التاني بدون نوع** (`requiredDocuments` · `missingDocuments` · `attemptsRemaining`) — اتلقطوا بـ `OpenApiDocumentTest` اللي اتكتب في الخطوة اللي فاتت. نفس الدرس المتكرر: `array_map` بيدّي `array<unknown>` و`foreach` بيدّي `array<string>`
3. 🟠 **تسريب حالة بين الطلبات جوّه الاختبار:** `Authenticate` middleware بيستدعي `shouldUse($guard)` اللي بيغيّر الـ **guard الافتراضي** لباقي العملية. في الإنتاج ده بيموت مع الطلب، جوّه اختبار بيفضل — فبعد أي طلب مُصادَق، `$request->user()` كان بيحلّ توكن على مسار **مالوش auth middleware أصلاً**. اتصلح في `TestCase::call()` (معيار #35 اتوسّع)
4. 🟠 **`withToken()` بيحط هيدر افتراضي على الـ test case** — فأي اختبار "بدون مصادقة" بعد helper بيستخدمه كان بيعدّي وهو غلط. لازم `withoutToken()` صراحة

### ⬜ مؤجّل من Phase 3

- **محرك فحص فيروسات حقيقي** (ClamAV أو خدمة) — الـ seam جاهز (`VirusScanner`)، والـ scanner الحالي بيرفض أي حاجة مش صورة ويرمي exception في production
- **OCR** — الفصل 3 §5/§6 بيطلبه لمطابقة الرقم والاسم. عمود `ocr_payload` موجود ومشفّر. مؤجّل لـ Phase 4 مع بيانات الرخصة
- **شاشة المراجعة للأدمن** — الـ Action جاهز ومختبَر (`ReviewVerificationAction`)، الواجهة Livewire في Phase 13
- **job تنظيف المستندات المنتهية** (`purge_after` بيتكتب عند الرفع) — محتاج طبقة الـ jobs
- **إشعار عند قرار المراجعة** — `security_event` بيتكتب، الإشعار الفعلي محتاج Phase 12

---

## Phase 4 — السائق والمركبات ✅ (2026-09-23)

**المصدر:** `book/RAFEEQ_Chapter_03_Detailed_Driver_Verification_Story.md` (كامل) + الخطة §874.

### 11 endpoint جديد (المجموع 27)

`GET driver/eligibility` · `GET/POST/DELETE driver/application` · `PUT driver/application/licence` · `POST driver/application/submit` · `GET/POST driver/vehicles` · `PATCH driver/vehicles/{v}` · `POST driver/vehicles/{v}/activate` · `POST driver/vehicles/{v}/documents`

**بوابة التوثيق بقى لها أول مستهلك حقيقي:** كل مسارات `/v1/driver` وراء `verified:government_id` — رفيق مايسمحش لهوية غير موثّقة تقدّم لتوصيل ناس. ما عدا `eligibility` نفسها، لأن غرضها يقول للشخص الناقص إيه، فتقييدها كان هيسيبه برفض من غير تفسير.

### القرارات الحاسمة

| # | القرار | السبب |
|---|---|---|
| 48 | **`VerificationType::DrivingLicence` اتضاف — بس مش مستوى ثقة خامس** | صور الرخصة محتاجة بيت: `identity_documents.user_verification_id` مش nullable، و`DocumentKind` في الـ ERD أصلاً فيها `licence_front/back` — يعني السكيمة اتصمّمت متوقّعة ده. وفي نفس الوقت الرخصة **مابتقولش** للراكب يثق بحد، بتقول إن الشخص مسموح له يسوق. فهي برّه `levels()` ومابتحركش `trust_level` |
| 49 | **نفس مسار الرفع الآمن لمستندات العربية** | استمارة العربية فيها اسم المالك وعنوانه — مش أقل حساسية من البطاقة. اتعمل `DocumentIntake` مشترك عشان ترتيب (فحص → تجريد → تخزين) يبقى في **مكان واحد**؛ نسخة تانية من ترتيب من 3 خطوات هي نسخة ممكن تفقد خطوة بالسكوت |
| 50 | **كود تكرار **واحد** لكل الحقول** | لو قلنا للمتقدّم **أي** بيان اتكرر (رقم قومي / رخصة / لوحة)، الـ endpoint يبقى أداة استعلام: "هل الشخص ده أو العربية دي على المنصة؟". المتقدّم الصادق مايحتاجش يعرف — بالنسبة له ده خطأ كتابة. الـ **reviewer** بيشوف التفصيل في `security_events` بـ `risk_level: high` |
| 51 | **صلاحية الرخصة لازم تزيد عن المراجعة نفسها** | المراجعة 24–48 ساعة (§4). رخصة بتخلص بكرة هتتعتمد وتبقى بلا قيمة فورًا — والسائق هيكون نشر رحلات. الحد (30 يوم) إعداد قابل للتعديل، و**بيتفحص تاني عند التقديم** مش وقت الكتابة بس: الطلب ممكن يقعد أسابيع في draft |
| 52 | **الموافقة على السائق بتعتمد عربيته، والإيقاف بيوقّفها** | سائق معتمَد وعربيته pending = سائق مايقدرش ينشر حاجة ومفيش حاجة على الشاشة تفسّر. وسائق موقوف وعربيته معتمَدة = ممكن يفضل يشيل ناس من أي مسار كود بيفحص العربية بس |
| 53 | **الأرقام مش بتترجّع للشخص اللي كتبها** | الرقم القومي والرخصة مخزّنين مشفّرين عشان محدش يحتاج يشيلهم واضحين. ترجيعهم يلغي ده كله مقابل حقل الشخص عارفه أصلاً. بيترجع بس **إن** الرقم موجود (`hasNationalId`) والتاريخ |

### حمايات آلية جديدة (`tests/Feature/ConventionsTest.php`)
بطلب المستخدم "خلي بالك من الأخطاء اللي حصلت قبل كده". الوعد بالانتباه اتكسر مرتين، فالأغلاط المتكررة بقت **تتلقط آليًا**:

| الفحص | المعيار |
|---|---|
| كل قيد قيم (`Rule::in`) لازم جنبه نوع معلَن | #39 |
| ممنوع مصطلحات داخلية في تعليقات `rules()` (بتتنشر للفريق الخارجي) | #38 |
| ممنوع `Illuminate`/`Laravel` في أي `Domains/*/Enums` | #12 |
| كل كود خطأ له status منطقي | #27 |

الفحص التاني لقط بقية فورًا في `RequestOtpRequest` — وكشف كمان إن `Str::between` بيستخدم `beforeLast`، فكان بيفحص الميثودز اللي بعدها كمان.

### باجات حقيقية اتكشفت
1. 🔴 **`firstOrNew(['user_id' => ...])` بيعمل mass-assignment للمفتاح** — و`user_id` مش في `#[Fillable]` **عن قصد** (مفتاح عمره مايجيش من طلب). كان بيرمي 500
2. 🟠 **lazy load في `$vehicle->driverProfile`** — `preventLazyLoading` بيرميه. الـ profile بقى بيتمرّر صراحة من الـ controller اللي عنده أصلاً
3. 🟠 **`assertApplicationIsEditable` كانت في كلاس غلط** — انتقلت لـ `DriverApplicationState` مع باقي الـ state machine

### أخطاء في الاختبارات (مش في الكود) — للتسجيل
- **الـ dataset في Pest بيتقيّم قبل ما الـ app يبوّت** — `config()` مش متاحة هناك، ولا جوّه closure. القيم بقت literals + تأكيد جوّه الاختبار إنها فعلاً برّه المدى المضبوط
- **`->or->` في Pest مش OR منطقي** — الطرفين بيتنفّذوا. الشرط بقى boolean واحد
- **`sole()` مش مقيّدة بالمستخدم** — اختبار بحسابين فيه صفّين من نفس النوع. الهيلبرز بقت تقيّد بـ `status = pending`
- **رقم الموبايل هو الهوية** — هيلبر بيستخدم الرقم الافتراضي بيرجّع **نفس** الحساب

### ⬜ مؤجّل من Phase 4
- **OCR** (§5/§6: مطابقة الرقم والاسم مع المستند) — عمود `ocr_payload` موجود ومشفّر، محتاج مزوّد OCR. الفحص البشري شغال بدونه
- **شاشة طابور المراجعة للأدمن** — `ReviewDriverApplicationAction` جاهز ومختبَر (10 اختبارات)، الواجهة Livewire في Phase 13
- **`expired_documents` تلقائيًا** — الحالة موجودة في الـ enum والـ state machine، محتاجة job يومي يفحص `licence_expiry` (Phase 15)
- **التأمين والفحص الفني** — الفصل نفسه بيعلّمهم "future"، بيتقبلوا دلوقتي بس مش مطلوبين
- **إشعار بقرار المراجعة** — `security_event` بيتكتب، الإشعار محتاج Phase 12

---

## Phase 5 — الأماكن والـ Corridors ونشر الرحلات ✅ (2026-09-23)

**المصدر:** `book/RAFEEQ_Chapter_04_Commute_Management_Story.md` (كامل) + الخطة §878 + Bible §3.9 و§Part 2 المشهد 3.

### 12 endpoint جديد (المجموع 38)

`GET/POST commutes` · `GET/PATCH/DELETE commutes/{id}` · `PUT commutes/{id}/route` · `PUT commutes/{id}/schedule` · `POST commutes/{id}/publish|pause|resume` · `GET places`

`PUT` مش `PATCH` للمسار والجدول: كل واحد فيهم **بيُستبدل بالكامل**، لأن نص مسار أو نص جدول يقدر يوصف رحلة مالهاش معنى.

### طبقة الجغرافيا (معيار #7 — أول تنفيذ فعلي)

كل سؤال جغرافي وراء `GeoQueryEngine` (توقيع Bible §3.9 حرفيًا). ممنوع أي `ST_*` أو استدعاء مزوّد برّه `app/Domains/Geo`.

| الملف | الغرض |
|---|---|
| `Contracts/GeoQueryEngine` | الباب الواحد |
| `Support/StraightLineGeoEngine` | خطوط مستقيمة + سرعة مفترضة، بدون مزوّد |
| `Support/CachingGeoEngine` | decorator على أي engine، بيكتب في `route_cache` |
| `Support/Haversine` · `Polyline` | المسافة، وترميز/فك polyline جوجل |
| `ValueObjects/Route` · `BoundingBox` | المسار والصندوق |
| `Shared/ValueObjects/Distance` · `WalkTime` | **نوعين مختلفين** عمدًا (فخ #19) |

### القرارات الحاسمة

| # | القرار | السبب |
|---|---|---|
| 54 | **`StraightLineGeoEngine` مابيرفضش يشتغل في production** | عكس `LogOtpSender` و`SignatureVirusScanner`. تقدير سفر تقريبي = منتج **أقل جودة**؛ رفع مستند غير مفحوص أو كود دخول مش واصل = منتج **مكسور**. ولو رفض، انقطاع المزوّد بيوقّف النشر كله، وده أسوأ من تقدير أخشن |
| 55 | **الصندوق بيتحسب من **كل** نقاط المسار + هامش** (فخ #18) | صندوق من الطرفين بس بيفوّت أي مسار بيتقوّس — وعرض بره صندوقه هو عرض **مش موجود** لراكبة واقفة جنبه، ومفيش مرحلة بعدين تقدر تصلّح ده. وكمان الهامش بيتقسم على `cos(lat)` للطول، لأن درجة الطول أقصر بعيد عن خط الاستواء (~14% عند القاهرة) |
| 56 | **المسافة والمدة عمرهم مختلف في الكاش** (فخ #20) | المسافة بين مكانين مابتتغيرش؛ المدة بتتغير. عمر واحد = إما دفع متكرر لرقم ثابت، أو تقديم مدة سفر من الشهر اللي فات |
| 57 | **إحداثيات الكاش بتتقرّب لـ 4 خانات (~11م)** | سائقتين بيحطّوا نفس بوابة الكومبوند مش هيطلّعوا نفس الـ float. كاش بمطابقة تامة = صفر hits |
| 58 | **المسار بيتحسب مرة واحدة، عند النشر** | المسودة بتتعدّل كتير، والسؤال للمزوّد على كل تعديل = فاتورة لرحلات محدش نشرها. فخ #16 الحقيقي: حلقة بتنادي المزوّد لكل مرشّح — بحث واحد ≈ 4 دولار |
| 59 | **التحقق من نقاط الالتقاء بالـ `max_detour_minutes` بتاع السائق نفسه** | رقم ثابت كان يرفض وقفات السائق موافق عليها، أو يقبل وقفات مش موافق عليها |
| 60 | **الإيقاف المؤقت مابيلمسش الأيام المولّدة** | الفصل 4: "paused commutes keep history". سائقة بتوقف أسبوع وترجع تلاقي مجموعتها سليمة |
| 61 | **الأرشفة بتلغي الأيام الفاضية بس** | يوم فيه ركّاب هو **التزام**. إلغاؤه بالسكوت بيسيب ناس مستنية توصيلة مش جاية — محتاج إلغاء مقصود بالتعويضات والإشعارات (مراحل لاحقة) |
| 62 | **المقاعد والسعر snapshot على كل يوم** | الفصل §6: "price changes affect only future scheduled trips". الراكبة اللي حجزت التلات بتفضل على شروط التلات |
| 63 | **رحلة المرة الواحدة بنفس شكل المتكررة** | يوم واحد في الـ mask، والبداية = النهاية. كده مفيش مستهلك واحد (بحث، حجز، توليد) محتاج حالة خاصة |

### أفق متدحرج + أخطر فخ في المشروع

التوليد **بأفق 30 يوم** مش لنهاية الجدول: 5000 عرض × ~110 يوم عمل = نص مليون صف يوم الإطلاق في أسرع جدول نموًا في النظام. أمر يومي (`commutes:generate-trips`، 3 صباحًا القاهرة) بيدحرج الأفق ويأرشف الجداول اللي خلصت.

**و`departure_at` بيتحسب لكل يوم على حدة** — مش مخزّن مقدّمًا. ده فخ #6: مصر بتطبّق التوقيت الصيفي بقانون من 2023. "07:05 القاهرة" وقت حيطة؛ تحويله لـ offset ثابت وقت الحفظ معناه إن كل رحلة بعد التحويل بتقوم بساعة غلط — وللراكب اليومي ده معناه يتأخر على الشغل. **اختباران** بيثبتوا نفس الساعة المحلية على جهتي التحويل (أبريل وأكتوبر) بـ offsets UTC مختلفة.

### باجات حقيقية اتكشفت
1. 🔴 **`sometimes` + `required_with` = ثقب في التحقق** — `sometimes` بيتخطّى مجموعة قواعد الحقل بالكامل لو الحقل **غايب**، فقاعدة `required_with` على النص الغايب من زوج عمرها ما بتشتغل. إرسال `lat` لوحده كان بيتقبل ويُتجاهل بالسكوت. الحل `nullable` بدل `sometimes` (معيار #41)
2. 🟠 **ترتيب غير محدَّد في قائمة الرحلات** — `latest()` على `created_at` (دقة ثانية) بيتعادل، ومفيش ترتيب معرّف. ده اللي بيخلّي القائمة المصفّحة تكرّر أو تفوّت صفوف. اتضاف tiebreak على الـ id
3. 🟠 **`seatsAvailable` خارج بدون نوع في العقد** — `max()` بيرجّع أوسع نوع في وسائطه. نفس درس `attemptsRemaining` في المرحلة 3، ولقطه نفس الاختبار

### أخطاء في الاختبارات — للتسجيل
- **الهيلبرز العامة في ملف اختبار مابتتحمّلش** لما تشغّل ملف تاني لوحده. المشتركة كلها في `tests/Pest.php`
- **الرقم القومي والرخصة واللوحة فريدين على مستوى المنصة** — أي اختبار بسائقين لازم يمرّر `seed` مختلف، وإلا التكرار بيترفض (والنظام صح والإعداد غلط)
- **اختبار انعطاف كان بيعدّي لسبب غلط** — النقطة اللي اخترتها كانت على الخط تقريبًا (أقل من دقيقة انعطاف)، فكانت هتعدّي أي حد. اتغيّرت لنقطة 10 كم شمال الخط (~7 دقايق)

### ⬜ مؤجّل من Phase 5
- **مزوّد مسارات حقيقي** (Google Directions أو غيره) — الـ seam جاهز بالكامل، والتبديل كلاس واحد + سطر config
- **`duration_in_traffic_seconds`** — العمود موجود بـ TTL ساعة موثّق، بس محتاج مزوّد بيرجّعه
- **إحصاءات الـ corridors** (`corridor_stats`، حالات الصحة) — الربط شغال، الحساب محتاج بيانات طلب حقيقية من Phase 6
- **`user_places` CRUD** (بيت/شغل محفوظين) — الجدول موجود من Phase 1، الشاشة محتاجة Phase 6
- **إنشاء الأماكن من الأدمن** — الكتالوج منسّق مش مفتوح للإضافة، والشاشة في Phase 13
- **إشعار الركّاب عند تغيير الميعاد** — الفصل بيطلبه، محتاج Phase 12
- **إيقاف الرحلات تلقائيًا عند انتهاء الرخصة** — `pauseUnpublishableOffers` جاهز ومختبَر، محتاج ينضم للأمر اليومي في Phase 15

---

## Phase 6 — محرك البحث والمطابقة ★ ✅ (2026-09-25)

**المصدر:** `book/RAFEEQ_Chapter_05_Search_and_Matching.md` + Bible §7.2 (استراتيجية البحث) و§7.3 (الكاش) والمشهد 4 (سكور نور 96/100).

### 8 endpoints جديدة (المجموع 46)

`GET search/commutes` · `GET/POST commute-demands` · `DELETE commute-demands/{id}` · `GET matches` · `GET/POST saved-searches` · `DELETE saved-searches/{id}`

### خط الأنابيب ذو الأربع مراحل

| المرحلة | من → إلى | الأداة |
|---|---|---|
| 1 — فلترة صارمة | ~50,000 → ~800 | SQL على أعمدة مفهرسة، **صفر جغرافيا** |
| 2 — مسافة المشي | ~800 → ~40 | حساب في PHP على صفوف في الذاكرة |
| 3 — الانعطاف | ~40 صف | المسار المخزّن وقت النشر، مفيش استدعاء جديد |
| 4 — التنقيط والترتيب | ~40 صف | نموذج الـ 100 نقطة |
| 5 — الكاش | ساعة | `match_scores` |

**الترتيب هو التصميم.** فخ #16 هو حلقة بتسأل المزوّد عن كل مرشّح — بحث واحد ≈ 4 دولار، فخمس بحثات لشخص واحد = 20 دولار. المرحلة 1 هي اللي بتخلّي المرحلة 3 ممكنة اقتصاديًا، وهي **مفيهاش جغرافيا خالص**.

### 🔴 أهم ضمانة في المشروع

فخ #15: قيد صارم يتحوّل لخصم نقاط. `$score = women_only && !woman ? 6 : 10` معناه **راجل بيظهر في نتائج مجموعة نساء فقط** — خرق أمان مش ترتيب.

الاستبعاد في **الاستعلام نفسه** (`HardFilters`)، قبل أي تنقيط. فمفيش تعديل في المعادلة بعدين يقدر يرجّعه، ومفيش caller جديد يقدر ينساه. و`gender` بيتقرا من **الحساب** مش من الطلب — محاولة إرسال `audiencePreference: women_only` مابتغيّرش الأهلية.

**اختبارات الاستبعاد (مش الترتيب الأقل):** الراجل · اللي اختار "أفضّل ما أقول" · محاولة التحايل بالطلب · الحظر في الاتجاهين (فخ #27) · سائق موقوف · رخصة منتهية · مقاعد خلصت · اليوم مش مطابق · برّه الصندوق · مشي أطول من المسموح · trust level أقل · موعد الحجز فات.

### نموذج الـ 100 نقطة

| المكوّن | الوزن | يكافئ |
|---|---:|---|
| التقاطع | 30 | كم من رحلة الراكبة مشترك |
| الجدول | 25 | قرب الميعاد من اللي طلبته |
| الانعطاف | 15 | قِلّة ما السائقة تلفه |
| الجمهور | 10 | **تفضيل** مش أهلية |
| الراحة | 10 | القواعد اللي طلبتها |
| السعر | 5 | ضمن الميزانية |
| الموثوقية | 5 | سجل الالتزام |

الأوزان دي **بتقول رفيق إيه**: التقاطع والجدول مع بعض أكتر من النص، لأن رحلة مش رايحة في طريقها في الوقت اللي محتاجاه مش مطابقة مهما كانت مريحة. والسعر 5 بس، لأن ده **مشاركة تكلفة مش سوق**.

### القرارات الحاسمة

| # | القرار | السبب |
|---|---|---|
| 64 | **الاستبعاد في الاستعلام، التفضيل في التنقيط** | الفرق بين الاتنين هو الفرق بين خرق أمان وترتيب أقل |
| 65 | **سائق بدون تاريخ = درجة كاملة في الموثوقية** | البدء من الصفر معناه إنه عمره ما يتطابق، فعمره ما يبني التاريخ اللي هيخليه يتطابق. الثقة **تُكتسب بدليل الفشل**، مش تُحجب لغياب دليل النجاح |
| 66 | **كارت واحد لكل رحلة، مش لكل يوم** | بحث متكرر على شهر كان هيرجّع نفس الرحلة 20 مرة ويزقّ كل السائقين التانيين برّه أول شاشة |
| 67 | **المسار المنشور بيُعاد بناؤه من الـ polyline المخزّن** | الطريق ماتغيّرش، والهدف من حسابه مرة واحدة عند النشر هو ما ندفعش فيه تاني |
| 68 | **الـ signature فيه الـ user id** | اتنين بنفس المعايير بيشوفوا نتائج مختلفة لو واحد محظور من سائقة والتاني لأ — مشاركة صف كاش بينهم بتسرّب ده |
| 69 | **الإحداثيات بتتقرّب لـ 3 خانات (~110م) قبل الـ hash** | تحريك الدبوس متر واحد نفس السؤال؛ كاش بمطابقة تامة = صفر hits |
| 70 | **الإشعار من العرض ناحية الطلبات، مش العكس** | السائقة عمرها ما تشوف مين كان مستني — بس إن حد انضم |
| 71 | **الإشعار بيعيد تشغيل محرك البحث الحقيقي** | مقارنة "قريبة كفاية" أرخص كانت هتبلّغ ناس عن رحلات البحث نفسه مش هيوريهالهم. جوابين لنفس السؤال = جواب زيادة |
| 72 | **الـ job بياخد id مش موديل** | موديل مُسلسَل ممكن يوصف عرض اتوقّف في الثواني اللي بين الإرسال والتنفيذ |
| 73 | **البحث محتاج بروفايل كامل بس مش توثيق** | البحث هو إزاي حد يقرر إن رفيق يستاهل التوثيق. تقييده بيخلّي المنتج **غير قابل للتقييم** |

### باجات حقيقية اتكشفت
1. 🔴 **N+1 حقيقي لقطه `preventLazyLoading`** — الـ Resource بيقرا `driverProfile->user` (الاسم العام ومستوى الثقة) وأنا ما حمّلتهوش. صفحة نتائج كانت هتعمل استعلام لكل سائق
2. 🟠 **`filters` خارج بدون نوع في العقد** — العمود JSON فالمولّد مايعرفش يوصف عناصره. اتوصف صريحًا، وده كمان بيوثّق إن البحث المحفوظ بيشيل بالظبط اللي البحث بيقبله

### أخطاء في الاختبارات — للتسجيل
- **الاسم العربي بيطلع JSON-escaped** (`م...`) — تأكيد `toContain` على النص الخام بيفشل لسبب ترميز مش لسبب حقيقي. التأكيد الإيجابي على الـ payload المفكوك، والسلبي على النص الخام (أسماء المفاتيح ASCII)
- **اختبار الجدول كان premise غلط** — طلبت نافذة بعد الميعاد بـ55 دقيقة وتوقعت نقاط > 0، والتلاشي بيوصل صفر عند 30 دقيقة

### ⬜ مؤجّل من Phase 6
- **إحصاءات الـ corridors** (`corridor_stats`، حالات الصحة) — فيه بيانات طلب حقيقية دلوقتي، الحساب محتاج Phase 14
- **`delivered_at` / `clicked_at`** — الأعمدة موجودة، التسليم الفعلي محتاج Phase 12
- **job يومي لإنهاء الطلبات المنتهية** — `expireOverdue()` جاهز ومختبَر، محتاج ينضم للجدولة
- **`wants_return_trip`** (رجلة العودة) — العمود موجود من Phase 1، الواجهة محتاجة قرار منتج
- **الترتيب بالصفحات (pagination)** — النتائج محدودة بـ20، والصفحات محتاجة قرار UX

---

## Phase 7 — طلبات المقاعد والحجوزات والمجموعات ✅ (2026-09-25)

**المصدر:** الفصل 6 (`RAFEEQ_Chapter_06_Booking_and_Confirmation.md`) + الخطة §889 + مشهد 10 في الـ Bible (مريم بتنضم للمجموعة دايم).

### 27 endpoint جديد (المجموع 73)

| المجموعة | Endpoints |
|---|---|
| طلب المقعد | `POST commutes/{id}/seat-requests` · `GET seat-requests` · `DELETE seat-requests/{id}` |
| الحجوزات | `GET my-bookings` · `GET bookings/{id}` · `PATCH bookings/{id}/cancel` |
| ناحية السائق | `GET driver/seat-requests` · `POST .../{id}/approve` · `POST .../{id}/reject` · `GET driver/bookings` |
| نقطة الالتقاء المخصصة | `POST seat-requests/{id}/pickup-request` · `POST groups/{id}/pickup-request` · `GET pickup-requests` · `POST pickup-requests/{id}/accept-alternative` · `GET driver/pickup-requests` · `POST driver/pickup-requests/{id}/approve` · `.../suggest-alternative` · `.../reject` |
| المجموعة | `GET groups` · `GET groups/{id}` · `GET groups/{id}/members` · `POST groups/{id}/leave` |
| الحضور والغياب | `GET/POST groups/{id}/attendance` · `GET/POST groups/{id}/absences` · `DELETE groups/{id}/absences/{id}` |

### 🔴 أخطر اختبار في المشروع — اتقفل أخيرًا

كان مؤجّلًا من Phase 1. `ApproveSeatRequestAction` بيقفل صف الرحلة بـ `lockForUpdate()` **قبل** ما يقراه، وكل الفحوص جوّه القفل، والزيادة `increment()` بجملة SQL واحدة.

الاختبارات في `SeatConcurrencyTest` (13 اختبار) بتثبّت الضمانة من **تلات جهات**، وكل واحدة صريحة بإنها بتغطي أنهي طبقة:

1. **تسلسليًا:** 10 موافقات على 3 مقاعد → 3 بالظبط، والرفض جاي من الفحص **جوّه القفل**
2. **الداتابيز نفسها:** `CHECK (seats_taken <= seats_total)` بترفض `seats_taken = 4` مباشرة، وبترفض `increment` في SQL خام فوق السعة
3. **إن القفل فعلاً مأخوذ:** `DB::listen` بيتأكد إن الـ SQL المُنفَّذ فيه `for update` على `scheduled_trips` وإن الزيادة `seats_taken = seats_taken + …`

**اللي الاختبارات دي مش بتقدر تثبته، ومكتوب بصراحة في رأس الملف:** 10 اتصالات متوازية حقيقية مستحيلة تحت `RefreshDatabase` (كل اختبار جوّه transaction ما بتتعملهاش commit، فاتصال تاني مش شايف البيانات أصلاً وهيستنى على القفل لحد timeout). الاختبار الحقيقي بتوازي فعلي مكانه بيئة تكامل بداتابيز مكتوبة — مسجّل تحت في المؤجّل، مش متظاهر بيه.

### القرارات الحاسمة

| القرار | السبب |
|---|---|
| **الموافقة = عملية واحدة للتجربة والالتزام** | المشهد 10 صريح: الموافقة على `recurring` بتولّد حجوزات لكل الرحلات الجاية وبتحوّل `trial` → `member`. التجربة طلبت يوم، الملتزم طلب نمط أيام — نفس الحلقة. الرد شكل واحد (`SeatApprovalResource`) بدل endpoint لكل نوع |
| **يوم مليان في الالتزام = يتخطى ويتبلّغ، مش يفشل الكل** | رفض عضوية شهر كامل بسبب أربعاء واحد مليان بيخلّي الالتزام المتكرر شبه مستحيل. الأيام المتخطية بترجع في `skippedDays` بالسبب — والسائقة تشوفها فورًا مش بعد أسبوعين |
| **لو ولا يوم واحد ينفع → ترجع 409 والـ transaction بتترجع** | بديلها عضوية في مجموعة من غير أي رحلة، والطلب بيتقفل على الفاضي. كده الطلب يفضل مفتوح لما مقعد يفضى |
| **القفل على الرحلات بترتيب `trip_date` واحد** | موافقتين متكررتين على نفس الرحلة ممكن يمسكوا نفس القفلين بترتيبين معاكسين = deadlock. الترتيب الثابت هو كل الدفاع |
| **ترقية قائمة الانتظار = `waitlisted → pending`، مش حجز** | في رفيق السائق هي اللي بتقرر مين يركب معاها. حجز تلقائي لمجرد إن حد تاني لغى معناه حط غريب في عربيتها من غير ما تقول أبدًا "أيوه" |
| **ترقية واحدة لكل مقعد فضي** | ترقية الصف كله بتحوّل إلغاء واحد لخمس أشخاص متأملين على مقعد واحد، أربعة منهم بيعرفوا بالرفض |
| **`added_minutes`/`added_km` بتتحسب عندنا** | هي نفسها اللي `max_detour_minutes` بتتقاس عليها. راكب يقدر يبعتها = راكب بيقرر السائقة هتلف قد إيه عن طريقها. اتشالوا من `#[Fillable]` كمان (باج حقيقي، تحت) |
| **القياس مقابل المسار **كما هو منشور** (بنقاط الالتقاء الموجودة)** | مقارنة بخط بداية→نهاية مجرّد أسوأ من مفيدة: رحلة بتلف أصلاً لراكبين موجودين هتخلّي الوقفة التالتة تبان إنها **بتوفّر** وقت |
| **اقتراح بديل = عرض مقابل، مش قرار** | تطبيقه فورًا معناه نقل صبح حد من غير سؤاله — عكس الحاجة اللي الـ flow كله موجود يمنعها. وضفنا `accept-alternative` للراكب، لأن اقتراح محدش يقدر يقبله طريق مسدود |
| **الغياب: `releases_seat` هو البند الوحيد اللي له أثر** | مضبوط = الحجوزات بتتلغي فعلاً والمقعد يتعرض على قائمة الانتظار. مش مضبوط = المقعد يفضل للعضو والعربية تمشي وهو فاضي. والافتراضي `false` لأن تحرير مقعد بيديه لحد تاني وممكن ياخده |
| **إلغاء الغياب مابيرجّعش الحجوزات** | المقاعد اترجعت وممكن بقت لحد تاني. إلغاء الغياب بيرجّع خطط العضو، مش خطط الناس التانية |
| **المغادرة = إخطار، والمقاعد بعد المهلة تتحرر فورًا** | المقاعد جوّه المهلة تفضل للعضو (هو لسه بيسافرها)، واللي بعدها ترجع للعرض وهي لسه فيها وقت تتملي |
| **السائق مايسيبش مجموعته** | المجموعة موجودة لأن رحلته موجودة. "الكل بيسافر إلا اللي بيسوق" مش حالة تتمثّل. الإيقاف/الأرشفة هي العملية المقصودة |
| **`commute_groups.seats_open` مش بيتقرا** | عدّاد مفكوك من غير كاتب واحد بيعطب أول ما واحد ينسى يحدّثه، و"كام مقعد فاضي" سؤال **لكل يوم** مش عمود واحد. الـ API بيحسبه من أقرب رحلة جاية (استعلام واحد مفهرس) |

### تعارضات مع المصادر — موضّحة مش مسكوت عنها

1. **`effective_from = specific_date`** — الـ ERD بيذكرها كقيمة لـ `pickup_point_requests.effective_from`، بس **مفيش عمود يحمل أي تاريخ**. الاختيارات كانت: نخزّن تاريخ في عمود موثّق إنه كلمة مفتاحية، أو نقبل قيمة بتعمل نفس اللي `next_trip` بتعمله. الاتنين غير صادقين. **منفَّذ `next_trip` بس**، والقرار السكيمي مسجّل في `DEPLOYMENT.md`.
2. **`SeatRequestStatus::Ended` (جديدة، مش في الـ ERD)** — لازمة، والسبب باج حقيقي تحت (#1). الـ ERD بيسرد 6 حالات ومفيش واحدة منهم بتقول "الموافقة عاشت أطول من العضوية اللي عملتها". `expired` كذب (حد **رد** فعلًا) وهي اللي جرد الطلبات المنتهية بيدور عليها؛ `withdrawn` بتقرا إنه سحب قبل الرد. العمود `varchar(20)` من غير CHECK، والعمود المولّد بيشوف `('pending','approved')` بس — فالإضافة **كود بس، من غير migration**، ووجودها بره القائمة دي هو بالظبط اللي بيفضّي المكان.
3. **قيد ERD §20 #7** ("حجز واحد للراكب في الرحلة") — نيّته محفوظة، بس **حجز ملغي مش حجز**. تفاصيل في الباج #2.

### باجات حقيقية اتكشفت

1. 🔴 **اللي ساب مجموعة عمره ما كان يقدر يرجع.** القاعدة "طلب مفتوح واحد لكل راكب لكل رحلة" بتحسب `approved` كمفتوح — صح وهو راكب — والقاعدة منفَّذة بعمود مولّد فريد مش بكود بس. فالموافقة المستهلكة بتفضل ماسكة المكان للأبد: 409 على كل محاولة رجوع، محدش (لا هو ولا السائقة) يقدر يفكّها. الحل: إكمال مهلة المغادرة بيقفل الطلب بـ `Ended`.
2. 🔴 **راكب لغى حجزه في يوم عمره ما كان يقدر يتحجّز فيه تاني — و500 مش رفض.** `assertNoDuplicateBooking()` بتسمح بده صراحة ("اللي لغى وغيّر رأيه المفروض يقدر يحجز")، بس الـ unique index كان على `(scheduled_trip_id, passenger_user_id)` **من غير أي اعتبار للحالة**. فالكود والسكيمة بيتعارضوا، والسكيمة بتكسب بأبشع طريقة متاحة: `PDOException` → 500. الحل: migration جديدة بتضيّق القيد على الحجوزات القائمة بس (`live_booking_key` مولّد، نفس تقنية `users.phone_e164_active`). **الطريق اللي بيوصل له:** حد يسيب مجموعة ويرجع — يعني الباج الأول هو اللي كشف التاني.
3. 🟠 **`added_minutes`/`added_km` كانوا في `#[Fillable]`** رغم إن الـ migration نفسها مكتوب فيها "computed by us, never claimed by the requester". أي مسار بيمرّر input لـ `fill()` كان بيخلّي راكب يعلن انعطاف 0.1 دقيقة ويعدّي فحص `max_detour_minutes`. اتشالوا هم و`alternative_place_id` (ده رد السائق، مش الطلب).
4. 🟠 **مكان في قائمة الانتظار بيتكرر.** `nextWaitlistPosition` كانت `count + 1` — مع تلاتة في 1، 2، 3، أول ما رقم 2 يسحب الـ count يبقى 2 والجاي ياخد 3، نفس المكان اللي حد واقف فيه. بقت `max(position) + 1`، والـ count بيقرر لو الصف مليان بس (ده فعلاً سؤال عن عدد المستنيين).
5. 🟠 **فراغ في ترقيم الصف.** حد يسيب وسط الصف كان يخلّي اللي وراه يقرا مكان أبعد من مكانه الحقيقي ("تالت" وهو تاني). `renumber()` بقت تتنادى من الترقية والسحب والرفض.
6. 🟠 **N+1 لقطه `preventLazyLoading`** — `GroupMemberResource` بيقرا `notice_period_days` من المجموعة عشان يقول امتى آخر يوم لعضو مغادر، وأنا ما حمّلتهاش في `members()`. استعلام لكل عضو.

### الشغل الخفي الجديد — `memberships:roll-forward`

أمر يومي 3:30 ص القاهرة (بعد `commutes:generate-trips` عن قصد). تلات حاجات بالترتيب ده:

1. الطلبات اللي محدش ردّ عليها بتنتهي
2. مهل المغادرة اللي خلصت بتتقفل (+ الطلب بياخد `Ended`)
3. الأعضاء الملتزمين بيتحجزلهم على الأيام اللي المولّد عملها بعد ما انضموا

**البند التالت هو نفس الفشل الصامت بتاع `commutes:generate-trips`، طبقة أعلى:** الموافقة بتحجز على الـ 30 يوم الموجودين **دلوقتي**. بعد أسبوعين المولّد عمل 14 يوم جديد ومحدش محجوز عليهم. العضوة فاكرة إنها ملتزمة، شاشة المجموعة بتقول كده، وفي صباح بعد خمس أسابيع **العربية مابتوقفش لها**. الترتيب (2 قبل 3) مختبَر في `BackgroundWorkTest`، ومراقبته بـ SQL في `DEPLOYMENT.md`.

### ملاحظة عقد للفريق الخارجي

`json_encode` في PHP بتكتب الـ float `0.0` كـ `0`. يعني أي حقل `number` قيمته عدد صحيح بيوصل من غير علامة عشرية (`onTimePct`, `addedMinutes`, `addedKm`, والإحداثيات). في Dart لازم `num` بعدين `.toDouble()` — القراءة المباشرة كـ `double` بترمي exception على القيمة دي بالظبط. اتوثّق في وصف الـ OpenAPI (قسم Numbers) بعد ما اختبار وقع عليها.

### أخطاء في الاختبارات — للتسجيل

- **الـ helper كان بيغيّر جنس الراكب** — `submitGovernmentId()` كانت بتنادي `completeBasicProfile()` من غير شرط، واللي بتحدّد `gender => woman`. فاختبار الأمان "راجل يطلب مقعد في رحلة نساء فقط" كان بيحوّل الراجل لست قبل الطلب، فالاختبار كان بيعدّي وهو مش بيختبر حاجة. اتصلح بفحص `profileStatus` الأول. **ده بالظبط نوع الفشل اللي الـ suite موجود يمنعه.**
- **السفر في الزمن بيموّت التوكن** — `travel(47)->hours()` خلّى اختبار عن نافذة الطلب يرجع 401: كان بيأكّد على الجلسة مش على الصف. الصح: نخلّي الطلب قديم في الداتابيز. ونفس الحاجة مع سفر 8 أيام — **توكن السائق** كمان بينتهي، مش الراكب بس.
- **`assertJsonPath('...', 0.0)` بيفشل** — الـ JSON بيرجّع `0`. مقارنة رقمية `(float)` بدل تأكيد متطابق (وطلعت ملاحظة عقد حقيقية، فوق).
- **الاسم العام للراكب `سارة` مش `مريم`** — `passenger()` و`completeBasicProfile()` بيستخدموا اسمين مختلفين. توقّع غلط مني، مش باج.

### ⬜ مؤجّل من Phase 7
- **اختبار توازي حقيقي** (10 اتصالات متوازية على آخر مقعد) — مستحيل تحت `RefreshDatabase`؛ مكانه بيئة تكامل بداتابيز مكتوبة
- **رسوم الإلغاء** — سؤال مفتوح 7، مؤجّل لـ Phase 8. الرسم = صفر دايمًا، وده **قرار واعي** مش نسيان
- **إزالة عضو بواسطة السائق** — الأعمدة موجودة، مش في نطاق §889، والحظر في Phase 11 (الأمان)
- **`effective_from = specific_date`** — محتاج قرار سكيمة (فوق)
- **`on_time_pct` / `rides_together_count`** — بيتحسبوا من رحلات مكتملة، والحساب في Phase 9
- **الإشعارات** — الترقية والموافقة والرفض كلهم لازمهم إشعار. مفيش حاجة بتتبعت من جوّه transaction (فخ #3)، ومختبَر إنها مش بتتبعت. Phase 12
- **`group_attendance` من غير رد** — `no_response` حالة موجودة، والجرد اللي يحوّل اللي ما ردّوش محتاج قرار منتج

---

## سجل التقدّم (الأحدث فوق)

- **2026-11-05** — **حسابات عمر وأحمد بقت كاملة في الـ seeder: سواق وراكب، برحلات على الأيام الجاية.**

  `TesterAccountsSeeder` (بيشتغل جوه `DemoDataSeeder` وكمان من `demo:refresh`). **كسواق:** توثيق 5/5، عربية متراجعة، commute بعد الضهر أيام الأسبوع وcommute في الويك إند، ركاب على الأيام الجاية، طلبات بكل الحالات، رحلات فاتت بتقييمات وعمولة. **كراكب:** حوالي 10 كراسي جاية، كرسي تجربة على commute الويك إند بتاع التاني، طلب مستني، عرض مضاد، قايمة انتظار، عرض كرسي مفتوح، كل حالات التاريخ، طلبين محفوظين، بحث سابق وإشعارات.

  آمن يتكرر: اللي موجود مابيتكررش والكراسي بتتكمّل على الأيام الجاية. 🔴 وبيقفل أي عمولة من أسابيع فاتت، لأن عمولة الـ seed كانت هتبقى متأخرة بعد أسبوع وتوقّفهم عن النشر. وبالمناسبة: بتات الأيام **سبت=1، حد=2، … جمعة=64**، وكان فيه غلط مني في handover بتاع TRIPS-21 واتصلّح بكومنت.

- **2026-11-01** — **فجوات شاشات الاكتشاف (DISCOVER-1 → 15): البحث والتفاصيل والطلبات وطلب الكرسي.** كله إضافي، مفيش حقل اتشال أو اتغيّر اسمه.

  **تفاصيل الرحلة للراكبة (DISCOVER-1):** `GET /commutes/{commute}/public` جديد — نفس شروط ظهور البحث، ومن غير توثيق. بيرجّع نقط السواق المقترحة بالـ `id` اللي طلب الكرسي بياخده كـ `suggestionId` وبوقت تقريبي لكل نقطة، وأيام الرحلة (`daysMask`)، والأيام الجاية بالكراسي الفاضية ووضعها في كل يوم، والقواعد والعربية والسواق. 🔒 **خط الطريق مقصوص حوالي 1 كم من كل طرف وأسماء المناطق بس** لحد ما يبقى عندها كرسي مؤكَّد، بعدها الخط كامل (Q2، SAFE-18).

  **كارت البحث (DISCOVER-2، 3، 5، 6، 7):** وقت الوصول الموعود، ونقطة النزول الأقرب لوجهتها، وأيام الرحلة، ووقت تقريبي عند نقطة الركوب، و**`myStatus`** (طلبت قبل كده / عرض مقابل / قايمة انتظار / محجوز) و**`overlapsBooking`** (حجز تاني في نفس الوقت، BOOK-17) — على الكارت وعلى كل يوم في `otherDays[]`، واتحسبوا بـ query اتنين للصفحة كلها. و`otherDays[]` بقى فيه `departureLocal`. `vehicle.tier` و`hasAc` و`rules` موجودين على كل نتيجة (اتأكد).

  **عدد التقييمات (DISCOVER-4):** `ratingCount` على `person`، بنفس قواعد المتوسط بالظبط (مكشوف، رحلة مكتملة، مش متشال) — عمودين جداد في `user_stats` واتملوا من التقييمات الموجودة.

  **البحث الأخير والطلبات (DISCOVER-8، 9، 10، 12):** كل طرف بقى له `label` و`placeId` — اللي بعتته، أو أقرب مكان في الكتالوج في حدود 500 م، أو `null` (أحسن من اسم غلط). `DELETE /me/recent-searches/{search}` بيمسح صف واحد. الطلب (demand) بقى بيحفظ `womenOnly` و`rules` و`tier`، **والتنبيهات بقت بتحترمهم** (كانت بتتجاهلهم)، و`matchCount` = الرحلات المنشورة اللي اتطابقت وماشية في الـ 7 أيام الجاية. و`GET /places` بـ `lat`/`lng` من غير `q` = البحث العكسي للدبوس: الأقرب الأول ومعاه `distanceMetres`.

  **`/matches` (DISCOVER-11):** كل صف فيه شكل نتيجة البحث كامل (اليوم، الكراسي، النقط، الأيام التانية، الوضع)، محسوب من نقط الطلب وأيامه.

  **طلب الكرسي ووقت الركوب (DISCOVER-13، 14):** في عرض الراكبة بس: أوقات النقطتين وملخص الرحلة (`commute`)، والشكل كله اتوثّق. `pickup-preview` بيرجّع `estimatedPickupAt`، والحجز بيرجّع `pickupEta` — بعد ما المسار يتبني هو نفس الوقت اللي مهلة الانتظار بتبدأ منه.

  **اسم سعر الكرسي (DISCOVER-15):** الكود كان بيبعت `seatPricePiastres` في كل حتة والدليل كان كاتب `pricePerSeatPiastres` في 4 أماكن. الاسم الرسمي `seatPricePiastres`، والتاني بقى بيتبعت جنبه كاسم قديم بنفس القيمة. **186 endpoint.**

- **2026-11-01** — **مفيش ميعاد آخر للحجز، وقايمة الانتظار اتكتبت في الدليل زي ما هي متبنية (follow-ups 1.1 → 1.5، 2، 3، 6).**

  **الـ 21:00 اتشالت (R-5، N2):** الشركا قرروا مفيش deadline، ومفيش حاجة في المنتج محتاجاه — الطلبات مابتنتهيش (R-4)، الـ 16 ساعة lock هو اللي بيحمي اليوم المحجوز، والراكبة تقدر تطلب حتى من عربية ماشية. عمود `scheduled_trips.booking_deadline_at` **اتشال** (migration بتعمل drop، فالـ ~30 يوم المتولّدين اتصلّحوا مرة واحدة)، و`commute.booking_deadline_hour` اتشال من الـ config، و`bookingDeadlineAt` اتشال من شكل اليوم. اليوم بياخد طلبات لحد ما يتحرك، و`BOOKING_DEADLINE_PASSED` فضل باسمه (الأبلكيشن بيعرفه) بس معناه بقى "اليوم مشي" بس.

  **قايمة الانتظار (1.1):** الحد (10) بقى **إعداد أدمن** `booking.max_waitlist_size` في مجموعة "الحجز وقايمة الانتظار" (المجموعة اللي كان اسمها غلط "الفلوس" ومافيهاش ولا مفتاح). والسواق بقى بيوصله إشعار خاص **`waitlist_application_received`** لما الطلب ييجي على يوم مليان، بدل `seat_requested` اللي كان بيوعد بمقعد مش موجود.

  **الدليل:** §4.7 بقى بيشرح اللي كان متبني فعلًا ومش مكتوب: `kind` و`hasOtherConfirmedCommute` في inbox السواق، `/waitlist` هو الموافقة على طلب الانتظار، الطلبات مابتنتهيش، مقعد واحد في نفس الوقت (`BOOKING_ALREADY_BOOKED` + `overlapsBookingId`)، رحلات الستات ظاهرة للكل مع `403 SEAT_REQUEST_WOMEN_ONLY`، وحالات الطلب الجديدة. §4.5: الحذف بيلغي **كل** الأيام الجاية حتى المحجوزة. §4.12: رسوم معاينة الحظر **حقيقية** (كان مكتوب "دايمًا 0"). §4.14: جدول واحد بكل أنواع الإشعارات، ومعاها العمولة والكوبون و"السواق متأخر" +5/+10 — كلهم كانوا متبنيين ومش في الدليل، ودلوقتي عليهم اختبارات. **مفيش endpoint جديد (184).**
- **2026-11-01** — **قفل الـ OTP، والنوع ست/راجل بس، والإيقاف بقى جوّه الأبلكيشن بتظلّم، وناقل الحركة enum، والتوثيق اختفى من الراكبة (F1-5، F1-2، F1-3، F2-5، F2-8).**

  **التوثيق للسواقين بس (F2-8، PROF-12، D-0012):** الراكبة مابتوثّقش، فـ `GET /home` بقى بيرجّع `verification: null` لأي حساب مالوش capability سواقة، و`GET /account/verifications` بيرجع فاضي (`of: 0`، `rows: []`). `VerificationCentre::appliesTo()` هو المكان الوحيد اللي بيقرر. أول ما تضيف السواقة بيظهروا زي الأول. الرفع والتقديم ماتغيّروش.

  **ناقل الحركة (F2-5):** `vehicles.transmission` بقى `manual` أو `automatic` أو null (enum `Transmission` + cast، والعمود لسه varchar حسب المعيار #4). أي قيمة تانية `422`. migration بتحوّل القيم القديمة اللي معناها واضح (`Auto`، `AT`، `أوتوماتيك`، `مانيوال`…) وبتفضّي الباقي بدل ما تخمّن.

  **الإيقاف (F1-3، AUTH-19، D-0018):** الإيقاف بسبب السلوك بقى مش بيطلّع العضو من الأبلكيشن: `nextStep` بيبقى `HOME` والبانر من `user.suspension` (فيه `permanent: false` و`appeal`)، والقراية كلها شغّالة (الـ middleware `account.active` بقى بيعدّي الـ GET) وأي كتابة `403 ACCOUNT_SUSPENDED`. **الحظر النهائي بس** هو اللي بيرجّع `RESTRICTED_ACCOUNT` (عمود `is_permanent` على `account_suspensions`، و checkbox في صفحة Members). وسؤال التاسك "بيلغي الرحلات الجاية؟" — **آه** (D-0018 Q-027، PAY-46): أي إيقاف بيلغي كل كراسيها الجاية حتى جوّه الـ 16 ساعة من غير رسوم لحد (الكرسي لقايمة الانتظار)، وكسواقة بيوقف كل الـ commutes المنشورة بسبب `account_suspended`؛ ورفع الإيقاف مابيرجّعش حاجة. **التظلّم:** `POST /account/suspension/appeal` — واحد خلال 48 ساعة من الإيقاف، وتاني بس بدليل جديد خلال 48 ساعة من رفض الأول (`admin.suspension_appeal_hours`). جدول `suspension_appeals`، والأدمن بيقبل (بيرفع الإيقاف عن طريق `reinstate`) أو يرفض من صفحة Members. **184 endpoint.**

  **النوع (F1-2، AUTH-10، E5):** `PUT /account/profile/basic` بقى بيقبل `woman` أو `man` بس، و`prefer_not_to_say` بقت `422`. الحسابات القديمة اللي فيها القيمة دي فاضلة زي ما هي (الـ enum case لسه موجودة عشان الصفوف تتقري) ومحدش بيحوّلها لست أو راجل بالتخمين — بس مش بتعتبر ست في قاعدة women-only، ورفض الطلب على رحلة women-only بقى بيرجع `error.fields.reason: ["GENDER_NOT_SET"]` عشان الأبلكيشن يسألها ويحفظ بنفس الـ endpoint.

  **قفل الكود (F1-5):** الكود بقى عايش **5 دقايق** (كان 120 ثانية) و**3 محاولات غلط** (كانت 5). الغلطة التالتة بتقفل **الرقم نفسه** للغرض ده **5 دقايق** — مش الـ challenge بس، فطلب كود جديد مابقاش بيصفّر العدّ. وهو مقفول، `/auth/otp/request` و`/auth/otp/verify` الاتنين بيرجعوا `429 AUTH_OTP_LOCKED` ومعاه `Retry-After` و`error.fields.lockedUntil`. القفل متسجّل على الـ challenge في عمود `locked_until` (مش في الكاش، فبيعيش بعد flush والأدمن يقدر يشوفه)، وفيه حدث أمان `otp_locked` (medium). التلات أرقام إعدادات أدمن (`auth.otp.lock_seconds` جديد). القفل مابيقولش أي حاجة عن وجود حساب — scenario D لسه صح.
- **2026-11-01** — **بلاغاتي: استئناف القرار، وفلتر بالحجز، وتأكيد تفاصيل البلاغ (HISTORY-8، HISTORY-10، HISTORY-11). endpoint جديد — المجموع 183 بعد الدمج.**

  **HISTORY-10:** `POST /incidents/{incident}/appeal { reason }` — قاعدة D-0021: استئناف واحد، وتاني **بس بدليل جديد**، وبعدها نهائي، وكل واحد خلال **48 ساعة من القرار** (نفس إعداد `fees.appeal_hours` عشان كل الاستئنافات تمشي على رقم واحد). "دليل جديد" السيرفر بيتأكد منه بنفسه: عدد الملفات لازم يزيد عن وقت الاستئناف الأول (`incident_appeals.evidence_count`). البلاغ بيرجع **`APPEALED`** (حالة مفتوحة جديدة)، من غير ما يكون مع حد، وبـ SLA جديد على نفس سلّم الخطورة — عشان مايرجعش لنفس المراجع، ومايظهرش متأخر من أول لحظة. الرفض `422` بـ `error.fields.appeal`: `NOT_DECIDED` · `NO_APPEALS_LEFT` · `APPEAL_WINDOW_CLOSED` · `NEW_EVIDENCE_REQUIRED`. وبقى ممكن ترفع دليل على بلاغ اتقرر طول ما الاستئناف لسه متاح. كل قوائم "المفتوح" عند الأدمن (الطابور، العداد، بلاغات العضو) بقت بتقرا من `IncidentStatus::open()` بدل 4 نسخ مكتوبة باليد، والأدمن بيشوف سبب الاستئناف في صفحة الحالات.

  **HISTORY-8:** `GET /incidents?bookingId=` — بلاغاتها هي بس عن الرحلة دي. **HISTORY-11 (أسئلة):** `id` و`createdAt` موجودين، والترتيب الأحدث الأول، والبلاغ المتأخر `409 REPORT_WINDOW_CLOSED`. **باج حقيقي:** `evidenceCount` في القايمة كان دايمًا `0` لأن الـ resource كان بيقرا علاقة مش متحمّلة بدل الـ `withCount`. الاختبارات في `TripReportsTest`.

- **2026-11-01** — **سجل الرحلات: فلتر past/upcoming، وتقييمك على كل حجز، وتعديل التقييم بقى بيسيب اللي ماتبعتش (HISTORY-2، HISTORY-4 → HISTORY-7).**

  **HISTORY-2:** `GET /my-bookings?scope=past` (الحالات السبعة المنتهية، الأحدث رحلةً الأول) و`?scope=upcoming` (`PENDING`/`CONFIRMED` على رحلات لسه ماخلصتش، الأقرب الأول). الترقيم و`meta.hasMore` على القايمة المفلترة، ومن غير `scope` زي ما كان. الترتيب بميعاد الرحلة مش بميعاد إنشاء الحجز (`PassengerBookingScope`). **HISTORY-4:** كل حجز بيرجع `myRating` — تقييمك **إنت بس** أو `null`؛ العلاقة بتتحمّل مقيّدة بالـ reviewer عشان تقييم الطرف التاني مايتقراش من الداتابيز أصلًا. وصلّحنا `editableUntil`: كان بيرجع ميعاد عدّى، وكان `null` على تقييم الإلغاء رغم إنه قابل للتعديل.

  **HISTORY-5:** `PATCH /ratings/{rating}` بقى له `UpdateRatingRequest` لوحده: اللي ماتبعتش مابيتغيرش، و`"comment": null` بيمسح. **باج حقيقي اتكشف:** الـ PATCH كان شايل نفس request الإضافة، فـ`stars` كانت إجبارية والتعليق اللي ماتبعتش كان بيتمسح. **HISTORY-6/7 (أسئلة):** اتأكدنا واتثبتوا بـ `HistoryRatingRulesTest` — نجوم بس على `CANCELLED_BY_DRIVER` ← 201، وتعليق عليه ← 422 `VALIDATION_FAILED`. القابل للتقييم: `COMPLETED` و`ENDED_EARLY` وتقييم الإلغاء؛ الباقي ← 422 `TRIP_NOT_RATEABLE`. ⚠️ `ENDED_EARLY` لسه قابل للتقييم (عشان خروج الأمان) ومحتاج قرار من Omar لو عايزين نقفله.

- **2026-11-01** — **سجل الرحلات: كل حجز بقى عارف راح فين ومين سايق، وبلاغ "قلق على السلامة" بقى له تصنيف (HISTORY-1، HISTORY-9 — الاتنين beta blockers).**

  **HISTORY-1:** كل حجز في `GET /my-bookings` و`GET /bookings/{booking}` بقى بيرجع `commuteId` و`originLabel` و`destinationLabel` و`driver` (شكل `person` — **الاسم الأول بس**، من غير اسم كامل ولا تليفون ولا user id). نقطة الركوب والنزول هما `meetingPoint`/`dropoffPoint` الموجودين، وبيفضلوا متقرّبين (~110م ومن غير label) لو الحجز مش مؤكد أو اتلغى. الحقول بتظهر بس لما الكنترولر يحمّل العلاقات (`BookingResource::historyRelations()`)، عشان باقي الـ endpoints اللي بترجع حجوزات ماتعملش query لكل صف.

  **HISTORY-9:** تصنيف جديد `safety_concern` بأولوية **high** (مهلة 4 ساعات)، بدل ما التطبيق يبعت `other` اللي أولويته medium. و`false_arrival` شغال فعلًا (medium). الاختبارات: `BookingHistoryFieldsTest`، `TripReportsTest`.
- **2026-11-01** — **الـ Home بتاع الراكبة بقى بيغطّي كل حالاتها (HOME-1 → HOME-10، F3P-01 → F3P-11)، وكله إضافي.**

  **أنهي رحلة على الكارت (HOME-1):** الأول اللي بتحصل دلوقتي (الرحلة بدأت، أو ميعاد التحرك عدّى والسواق مابدأش — النهارده بس)، بعدين رحلة **خلصت عليها النهارده** (السواق لغاها، اتقفلت لأنه ما جاش، هي خرجت بسبب التأخير، أو اكتملت ولسه ماقيّمتش) لحد آخر اليوم بتوقيت القاهرة، بعدين أقرب رحلة جاية زي ما كان، وفي الآخر رحلة مكتملة مستنية تقييمها جوّه مهلة التقييم — **بس لو مفيش حاجة جاية**، عشان تقييم من أربع أيام مايخبّيش ركوبة بكرة.

  **`phase` (HOME-2):** السيرفر بيسمّي الحالة: `scheduled` · `driver_en_route` · `driver_arrived` · `on_board` · `driver_delayed` · `cancelled_by_driver` · `expired` · `exited` · `completed`. **كله متقري من اللي الرحلة سجّلته فعلًا** — الوصول من `trip_wait_timers.arrived_at` (وصول السواق المتأكد بالـ GPS)، الركوب من `attendance.checked_in_at`، والخروج من حالة الحجز. اليوم اللي اتقفل لأن السواق ما بدأش مكتوب على الحجز `exited_due_to_driver_delay` بسبب `trip_expired`، والكارت بيقول `expired` مش "إنتي خرجتي".

  **الكارت (HOME-3 → HOME-7):** `daysMask`، و`pickup` (المكان بنفس قاعدة `meetingPoint`، **ووقتها** = التحرك + المسافة لنقطتها — نفس اللحظة اللي مهلة الانتظار بتتحسب منها؛ اتنقل الحساب لـ `PickupTime` عشان الاتنين مايختلفوش)، و`dropoff` بالوصول الموعود لليوم، و`live` (الـ ETA من آخر نقطة العربية وصلتلها + مدد المقاطع المقاسة، عمره ما يبقى في الماضي، ومفيش ETA لو مفيش itinerary — مفيش أرقام مخترعة)، و`canLeaveWithoutFee` بنفس حكم `POST /bookings/{booking}/exit-without-fee`، و`endedAt` + أول اتنين من `GET /bookings/{booking}/alternatives` (كاش 5 دقايق لأن الـ Home بيتعمله polling)، و`completedAt` + `canRate` بنفس قواعد `GET /ratings/pending`.

  **تحت الكارت (HOME-8 → HOME-10):** `demandAlert` (الطلب اللي عنده أكتر matches **ماتفتحتش**)، و**endpoint جديد `POST /matches/{match}/opened`** — `clicked_at` كان في السكيمة من الأول ومحدش بيكتبه، فمن غيره العدد عمره ما كان هينزل. و`topMatches[]` خدت `demandTitle` و`seatsAvailable` و`driver.completedTrips` (جوّه الـ Home بس، `GET /matches` زي ما هو)، و`savedSearches[]` خدت `lastSearchedAt` من سجل البحث بنفس الـ signature، و`unreadNotifications` بنفس عدّاد الإنبوكس. **182 endpoint.**

  **مفتوح لعمر:** نوافذ "لحد ما تشوفها" متقدّرة بالوقت مش متتبّعة؛ والـ polling كل 30 ثانية.

- **2026-11-01** — **توثيق السواق بقى بأي ترتيب، والسيلفي إجباري، ورخصة العربية وشّين، وكل قرار بإشعار (F2-1، F2-2، F2-4، F2-14، F2-15).**

  **أي ترتيب (F2-1، PROF-13، E1):** الطلب والرخصة والعربية ومستنداتها **مابقوش محتاجين بطاقة متوافق عليها** — اتشال `verified:government_id` من كل مسارات `/driver/application` و`/driver/vehicles`، و`identity_not_verified` مابقاش blocker. الـ submit هو اللي بيجمع الخمسة: البطاقة والسيلفي لازم يكونوا **اتبعتوا** (pending أو approved) و`missing[]` بيسمّيهم. النشر لسه وراه البطاقة.

  **السيلفي (F2-2، B33):** موافقة الأدمن على السواق بترفض لو البطاقة أو السيلفي مش متوافق عليهم (`DRIVER_APPLICATION_INCOMPLETE` بـ `missing`)، والأدمن بيشوف "وافق عليهم من طابور التوثيق الأول". كان ممكن سواق يتعمد من غير وش متسجّل يتقارن بالبطاقة.

  **رخصة العربية (F2-4، F2-15):** نوعين جداد `registration_front` / `registration_back`، و`registration` القديم لوحده لسه كفاية لحد ما كل نسخ التطبيق تبعت الوشّين. وش واحد ← `missing` بيسمّي التاني والـ checklist بيقول `in_progress`. التأمين والفحص مقبولين ومابيمنعوش حاجة (اتأكد بتست). صور العربية اتشالت.

  **الإشعارات (F2-14، PROF-23):** `driver_item_approved` / `driver_item_rejected` (بـ `itemKey` و`rejectionReason`) على قرارات البطاقة والسيلفي والرخصة — **للسواق بس** (driver profile أو capability). `driver_verified` مرة واحدة في عمر الحساب (بدل `driver_documents_approved`)، و`driver_item_expiring` بدل `licence_expiring`.

- **2026-11-01** — **مسح الحساب، ودخول مراجعة المتاجر، والـ SMS بقى جاهز يتوصّل (F1-4، F1-1، F1-6 — beta blockers).**

  **مسح الحساب (F1-4، PROF-31، D-0028):** `GET /account/deletion` بيقول ينفع تمسح ولا لأ وليه، و`DELETE /account` بيرفض بـ `409 ACCOUNT_HAS_DEBT` (عليها فلوس على أي جانب) أو `409 ACCOUNT_HAS_TRIP_IN_FEE_WINDOW` (كرسي راكبة خلال 12 ساعة، أو كرسي محجوز على رحلة سواقة خلال 16 ساعة، أو رحلة ماشية). غير كده: كراسيها بتتلغي من غير رسوم (الكرسي للقايمة)، والـ commutes بتاعتها بتتأرشف والركاب بيتبلّغوا (من غير رسوم)، والطلبات المفتوحة بتتقفل، وكل الجلسات بتتلغي، وبتتجهّل (الاسم والصورة والإيميل والميلاد والأماكن والبحث المحفوظ وجهات الاتصال) والرقم بيتفك فتقدر تسجّل تاني. الرحلات والفلوس والتقييمات والبلاغات بتفضل من غير اسم. **فوري** — مفيش 30 يوم grace لحد ما Q-055 يتحسم، والمستندات لسه محفوظة لنفس السبب. وصفحة ويب `/delete-account` لجوجل بلاي: رقم ← كود `high_risk_action` (مايدخّلش حد) ← مسح، بنفس القواعد، ومابتعملش حساب لرقم مالوش حساب.

  **مراجعة المتاجر (F1-1):** `RAFEEQ_REVIEW_PHONE` + `RAFEEQ_REVIEW_OTP` — رقم واحد بكود ثابت **شغّال في production عن قصد**، مابيتبعتلوش SMS، وكل استخدام warning + `review_otp_issued`، والحدود زي أي رقم. `php artisan rafeeq:review-accounts` بيعمل الحساب (راكبة موثّقة + سواقة معتمدة برحلة منشورة + كرسي محجوز) وسواقة تانية للبحث. Idempotent.

  **الـ SMS (F1-6):** `HttpSmsOtpSender` (`RAFEEQ_OTP_DRIVER=http`) — POST واحد، أسامي الحقول ومكان المفتاح من الـ env، فالتوقيع مع أي مزوّد مصري بقى deploy مش release. الكود عمره ما بيظهر في لوج ولا في رسالة خطأ. **183 endpoint.**

- **2026-11-01** — **"انت طلبت تنزل هنا؟"، ونتايج نزاعات الدفع، وحالة women-only (W3 جزء 3: F-9، F-11، F-12، TRIP-17، L-11).**

  **النزول بدري (TRIP-20، PAY-28):** لو السواق نزّلها قبل نقطتها بأكتر من **1 كم** (من مكان العربية ساعتها) ومن غير ما تدوس "نزّلني هنا"، الحجز بيتعلّم وبيوصلها إشعار `early_drop_check`. بتجاوب بـ `POST /bookings/{booking}/early-drop`: **آه** ← الأجرة كاملة، **لأ** ← مابتدفعش (الأجرة بترجعلها رصيد على رحلتها الجاية)، السواق بيدفع **100% من الكرسي**، وبلاغ `dropped_early` بيتفتح للأدمن يراجع الـ GPS. لو ماجاوبتش مفيش حاجة بتحصل (ده Q-066 ومش متبني عن قصد).

  **من مكتب الأمان (F-11، F-12):** على بلاغ `payment` الأدمن بيختار: الراكبة كدبت ← 150% من الأجرة (والسواق بيرجعله حقه كامل)، السواق كدب ← 50%، أو الرسوم الإضافية ماوصلتش ← بترجع من دين السواق لدين الراكبة. وعلى بلاغ `women_only_misuse`: **100% من الكرسي وإيقاف فوري لحد ما يدفع** (PAY-47). الفلوس والقرار في transaction واحدة. و**بلاغ `false_arrival`** بيحط عدم الحضور على نفس الحجز تحت المراجعة تلقائي (TRIP-17). والحجز بقى بيرجع `feeLinePiastres` و`feeLineReason` (L-11 — كانت ناقصة). **179 endpoint.**

- **2026-11-01** — **رسوم السواق اتبنت، ومعاها المعاينة قبل التأكيد (W3 جزء 2: F-4 → F-10، C-5 → C-10، X-4).**

  **الإلغاء قبل الرحلة (PAY-23):** لكل كرسي متأكد، حسب الوقت اللي فاضل للمعاد: **16 ساعة أو أكتر: 0 · 10–16: 10% · أقل من 10: 25%** — على شيل راكب واحد (endpoint جديد `POST /driver/bookings/{booking}/cancel` بسبب)، و"Cancel today"، والإيقاف المؤقت، والحذف، وتغيير العربية، والحظر. **الإيقاف الأوتوماتيكي** (عربية موقوفة، رخصة خلصت، عمولة ماتدفعتش) **مالوش رسوم**. **المعاينة (C-9):** `GET /trips/{trip}/cancel-preview` و`GET /commutes/{commute}/cancel-preview?action=pause|delete|replace_vehicle` بترجع `{affectedSeats, feePiastres, reason, perTrip[]}` بنفس الحسبة اللي بتتحسب بعدين، ومعاينة الحظر بقت بترجع الرسوم الحقيقية.

  **الرحلة اللي اتحركت (PAY-24، PAY-25):** السواق بيدفع **100% من كل كرسي** لأي سبب. الراكبة اللي كانت راكبة: لو السبب عطل/حادثة/طوارئ بتدفع نصيب المشوار اللي عدّى 25% من مشوارها (محسوب من مكان العربية لما وقفت)، وإلا مابتدفعش حاجة — والحجز بقى `WAIVED` عشان الـ sweep مايحاسبهاش على الأجرة كلها (كان bug). **السواق ماجاش (PAY-26):** 50% من كل كرسي، و**التأخير اللي خلّى راكبة تمشي أو تبدّل (PAY-29):** 25% بيتلغي لو اليوم بقى no-show. **"نزّلني هنا" بقى أجرة كاملة** (PAY-27).

  **الاعتراض:** السواق بيعترض على أي رسوم في 48 ساعة بـ `POST /account/debt/entries/{entry}/appeal`، والأدمن بيحسم من `/admin/payments`، ولو اتقبل الرسوم بترجع رصيد. كل رسوم بتوصل في إشعار واحد للفعل كله بالمبلغ و48 ساعة الاعتراض. **178 endpoint.**

- **2026-11-01** — **رسوم الراكب اتبنت: تلات عدادات، كل واحد بسلّمه (W3 جزء 1: F-1 → F-3، R-8، T-5).**

  **تلات عدادات منفصلة (قرار B4):** عدم حضور، إلغاء متأخر، تأخير في الركوب — `MISSED_COMMITMENT` القديم بقى تاريخ بس. كل عداد بيعدّ طالما الحوادث بتيجي ورا بعض بأقل من **90 يوم**، و90 يوم فاضيين بيرجّعوه للأول. **عدم الحضور:** تنبيه ثم 30/50/75/100% من سعر الكرسي (PAY-20). **الإلغاء المتأخر (خلال 12 ساعة):** تنبيه ثم ربع رسوم عدم الحضور في نفس الدرجة (7.5/12.5/18.75/25%)، و**الرسوم بتستنى لحد معاد التحرك ومش بتتدفع لو حد من قايمة الانتظار خد الكرسي** (PAY-21، R-8). **التأخير:** تنبيهين ثم 10/20/25% (PAY-22)، والإشعار بعد النزول زي ما كان. كل الأرقام في الإعدادات (مجموعة "الرسوم").

  الرسوم بتتكتب في دفتر الديون (جانب الراكب) فبتركب على رحلتها الجاية، والإشعار فيه المبلغ و"اعترض خلال 48 ساعة". **الاعتراض بيتقفل بعد 48 ساعة** (`APPEAL_WINDOW_CLOSED`)، والاعتراض المفتوح بيمنع الإيقاف بسبب الدين، والأدمن بيحسمه من `/admin/payments`: لو اتقبل، التنبيه مابيتحسبش والرسوم بتتشال (أو بتبقى رصيد لو كانت اتدفعت — PAY-10). و**"مش هقدر آجي" في الحضور المُعلَن بقى بيلغي الكرسي** بقواعد الإلغاء العادية (TRIP-26).

- **2026-11-01** — **الديون بقت دفتر واحد بجانبين، والجمعة بقت موعد حقيقي (W2: L-1 → L-12).**

  **الدفتر (PAY-08):** كل جنيه على أي حد لـ RAFEEQ بيتكتب في `debt_entries` من مكان واحد بس (`DebtLedger`)، و`debt_accounts` مجرد صورة منه بتتراجع كل ليلة. **جانبين لكل شخص ومايتخلطوش**: جانب السواق (عمولة أسبوعية) وجانب الراكب (رسوم بتركب على رحلتها الجاية كسطر لوحده — PAY-16). الكرسي بيبقى **PAID ساعة النزول** والعمولة بتتكتب على السواق في نفس اللحظة (PAY-07)، و`payments:settle-cash` بقى شبكة أمان بس. **مفيش سقف للدين** (PAY-15) — `DRIVER_DEBT_LIMIT_REACHED` و`GET /driver/balance` اتشالوا.

  **الجمعة (PAY-11 → PAY-13، PAY-45):** أمر جديد `payments:sweep-debts` كل ساعة: بعد جمعة الأسبوع اللي فات **+10% مرة واحدة** على اللي لسه ماتدفعش منه بس (بمفتاح يمنع التكرار، والغرامة ماتجيبش غرامة)، وتذكير واحد في اليوم من الساعة اللي في الإعدادات (الخميس "بكرة آخر يوم"، وبعد الجمعة "متأخر"، والخميس اللي قبل الإيقاف "تحذير"). اللي عليه حاجة من أسبوع فات: ممنوع ينشر أو يقبل ركاب (`DRIVER_COMMISSION_OVERDUE`) والرحلات المحجوزة ماشية. **بعد تاني جمعة: إيقاف السواقة** — كل رحلاته بتتوقف (`commission_unpaid`) وكل الكراسي الجاية بتتلغي حتى جوه الـ16 ساعة من غير رسوم، والركاب بيرجعوا قايمة الانتظار، ووضع الراكب شغال عادي.

  **الراكبة (PAY-17، PAY-46):** رسوم ماتدفعتش 14 يوم أو دين **فوق** 200 ج.م ← إيقاف فوري: كل كراسيها الجاية بتتلغي (الكرسي للقايمة والسواق مايدفعش حاجة)، وأي طلب أو قبول عرض كرسي بيرجع `RIDING_SUSPENDED_FOR_DEBT` بالمبلغ. **مفيش إيقاف وفيه نزاع مفتوح** (PAY-19). والإيقاف بيتفك لوحده أول ما يتدفع (السواق: مفيش متأخر، الراكبة: مفيش دين).

  **الدفع (PAY-09):** `GET /account/debt` (الجانبين + آخر المدفوعات والكوبونات) · `GET /account/debt/statements` (أسبوع سطر بسطر) · `POST /account/debt/payments` ("دفعت" بمرجع إنستاباي وإيصال اختياري) — **مفيش حاجة بتتخصم غير لما الأدمن يشوف الفلوس**. شاشة أدمن جديدة **`/admin/payments`**: الفلوس وصلت / مش لاقيينها بسبب، و**كوبون للطرف المتضرر** من رسوم اتحصّلت فعلًا (نصها، بحد أقصى كرسي — PAY-34)، و**رصيد يدوي**. صلاحية جديدة `debt.manage` لدور Finance. **174 endpoint.**
- **2026-11-01** — **الأمان والـ push: الحظر بقى بيحمي بجد، والتقارير ليها ميعاد، والموبايل أخيرًا بيرنّ.** (W6 — Feature 03 §7 X-3/X-4/X-6/X-7، §8)

  **X-4 (SAFE-15، D5، D6):** الـ trip summary بقى فيه id الطرف التاني (`otherPartyUserId` على الحجز، `passengerUserId` على حضور السواق) — **بعد ما الرحلة تخلص بس**، قبلها null عشان الـ id ده handle بيعيش بعد الرحلة. والحظر بقى **بيلغي كل الحجوزات الجاية بين الاتنين** على حساب اللي حظر (الغرامة صفر لحد W3)، وفيه `GET /safety/blocked-users/preview` يقول قبل التأكيد هيتلغى كام حجز وبكام. المحظور بيوصله «الحجز اتلغى» بس.

  **X-7 (SAFE-08، SAFE-09):** التقرير لازم يتعمل في **24 ساعة** من آخر الرحلة (`REPORT_WINDOW_CLOSED`)، وفيه 4 تصنيفات جديدة (`false_arrival`، `dropped_early`، `women_only_misuse`، `abusive_review`). الصوت **لسه لأ** (Q-007 مفتوح).

  **X-3/X-6:** الـ reliability بقى على 90 يوم وبأوزان الشركاء، ورقم بس — مابيوقفش حد. الـ trusted contacts بقوا 3 (اللي عنده أكتر بيفضلوا).

  **§8 الـ push:** `FcmPushSender` (FCM HTTP v1 بـ service account) جاهز ويتفعّل بـ `RAFEEQ_PUSH_DRIVER=fcm`، والـ token اللي FCM يقول إنه مات بيتمسح. وأحداث جديدة: تذكير قبل ساعة و10 دقايق، «السواق جايلك» لما يخلّص اللي قبلك، «السواق وصل»، متأخر +5/+10، المستندات اتقبلت/اترفضت، الرخصة قربت تخلص.

- **2026-11-01** — **قايمة الانتظار بقت قلب الحجز: الطلبات مابتنتهيش، والراكبة ماتمسكش مقعدين في نفس الوقت، والإيقاف بقى بجد.** (W4 — Feature 03 §2 C-8/C-11، §3 S-2/S-4، §4 R-1 → R-4/R-7، §7 X-2)

  **R-1/R-2 (BOOK-18، BOOK-19، C2):** الطلب على يوم مليان — يوم واحد أو متكرر كل أيامه مليانة — بقى **طلب انضمام لقايمة الانتظار** (`kind: waitlist_application`)، والسواق بيشوفه كده ومعاه `hasOtherConfirmedCommute`.

  **R-3 (BOOK-34):** لما سواق يأكدها، طلباتها التانية في نفس اليوم بتتحوّل لطلبات انتظار. 🔴 **واتقفلت ثغرة:** الحجز المكرر كان ممنوع على نفس الرحلة بس، فكانت ممكن تمسك مقعدين مؤكدين نفس الصبح على commuteين. دلوقتي `SameTimeBookings` بيمنع أي مقعد بيتقاطع في الوقت مع مقعد عندها (في الموافقة، وقبول العرض، والتمديد الليلي) — إلا في الـ switch، لأنه بيسيب القديم في نفس الـ transaction.

  **R-4 (BOOK-36):** الطلبات **مابتنتهيش** — اتشالت الـ 48 ساعة من كل المسارات (ماعدا الـ 3 دقايق بتاعة الطلب أثناء الرحلة)، وطلب اليوم الواحد اللي يومه عدّى بيتقفل `CLOSED_DATE_PASSED`.

  **R-7 (BOOK-32، C5):** الغياب بقى **إيقاف الراكبة**: لحد شهر أو من غير نهاية. المقعد **دايمًا** بيرجع لقايمة الانتظار، وهي نفسها بتنزل آخر القايمة متوقّفة (`paused_at`/`paused_until`) — مافيش عروض ليها وهي متوقّفة، وبعدها بتتعرض عليها زي أي حد. مافيش رجوع مضمون. `releasesSeat` بقى دايمًا true.

  **C-8 (COM-35، C6):** حذف الـ commute بيلغي **كل** الرحلات الجاية حتى المحجوزة، وبيبلّغ كل راكبة (الغرامة على W3).

  **C-11 (BOOK-31، C1):** رحلات الستات بس بقت **ظاهرة للكل** ومعلّمة `womenOnly`، والراجل بياخد `403 SEAT_REQUEST_WOMEN_ONLY` لو طلب، وفيه فلتر `womenOnly` في البحث.

  **S-2/S-4 (C11، C12):** الـ budget اتشال من البحث والطلبات والتقييم (نقطه راحت للـ reliability). و`PATCH /commute-demands/{demand}` بيعدّل الطلب المحفوظ أو يوقّفه (`paused`).

  **X-2 (BOOK-41، D2):** تقييم المقعد الملغي **نجوم بس** — أي comment أو tags بيترفض بـ 422.

- **2026-11-01** — **جوجل للطريق، ووقت التحرّك بقى بتاع رفيق، وحدود اللفّة بقت بتاعة المنصة.** (W5 — Feature 03 §2 C-1/C-2، §6 T-1/T-2، F-13)

  **C-1 (COM-31):** السواق مابقاش يبعت `maxDetourMinutes` ولا `maxWalkMinutes` — الاتنين بيترفضوا بـ 422. الحدّ بقى setting للأدمن لكل الرحلات: نقطة الراكب في حدود 1.5 كم من الطريق، واللفّة على الرحلة **كلها** مش أكتر من 10 دقايق **و** 5 كم (الاتنين لازم يتحققوا — `PickupDetour` بقى بيحسب الكيلومترات كمان)، و3 pickups + 3 drop-offs. كل حتة كانت بتقرا `max_detour_minutes` بتاع السواق بقت بتسأل `RouteSettings`، فالأدمن لما يغيّر رقم بيتغيّر على كل الرحلات مرة واحدة.

  **C-2 (COM-15، C9):** السواق بيقول **هيوصل إمتى**، ورفيق بيقول **يتحرك إمتى**. لو الجدول اتبعت من غير `departureTime` (بـ `promisedArrivalTime` بس) اليوم بيتعلّم `departure_is_computed`، وكل يوم بيتولّد بوقت تحرّك محسوب من الطريق وزحمة اليوم ده (`routeArrivingBy`). كل ما راكب يتأكد أو يمشي من يوم (`itinerary->bump`) بيتبعت job **بعد الـ commit** — عشان مكالمة جوجل ماتبقاش جوه الـ lock بتاع المقاعد — يحسب الوقت تاني من نقط الركاب المؤكدين بترتيب الطريق، ولو اتغيّر بيحرّك اليوم ويبعت للسواق `departure_time_changed`. 🔒 **جوه الـ 16 ساعة الوقت متجمّد.** يوم السواق كتب فيه `departureTime` بنفسه عمره ما بيتحرك — ده السلوك القديم ولسه مقبول.

  **T-1/T-2/F-13:** «وصلت» بقت لراكبة واحدة وبتترفض بعيد عن نقطتها بأكتر من 150 م (`NOT_AT_PICKUP`)، والـ grace بيبدأ من الأحدث بين الوصول وميعاد نقطتها. الـ +2 دقيقة اتشالت. `cancel-active` بياخد سبب من قايمة (`breakdown`/`accident`/`emergency`/`other`).

- **2026-11-01** — **السعر بقى أوتوماتيك، والعربية بقى ليها مقاعد معتمدة وفئة، والراكب يقدر يبقى سواق من غير ما يعيد التسجيل.** (W1 — Feature 03 §1، F2-6/F2-7، F1-7/F2-10)

  **السعر (P-1 → P-5، PAY-41 → PAY-44، PAY-48، D-0016/D-0025/D-0026):** السواق مابقاش يبعت `pricePerSeatPiastres` لا للـ commute ولا لـ `perDay`. السيرفر بيحسب: طول الطريق × سعر الكيلو (Standard / Comfort من فئة العربية) ÷ `max(approvedSeats, 3)` = نصيب السواق؛ العمولة = `max(النسبة × النصيب، الحد الأدنى 8 ج.م)` **فوق** النصيب، مش منه؛ والمجموع بيتقرّب لأقرب 5 ج.م (النص لتحت، إلا لو ده هيخلّي رفيق تاخد أقل من الحد الأدنى). كل رقم setting في `pricing.*` ومسجّل في الـ catalogue. السعر بيتجمّد على كل يوم رحلة (`seat_price_piastres`، `driver_share_piastres`، `commission_piastres` + المدخلات). `FeeSplit` و`FairPriceSuggestion` اتشالوا، و`price-suggestion` بقى `GET /commutes/{commute}/price` read-only.

  🔒 **مين يشوف إيه (P-3):** الراكبة بتشوف `seatPricePiastres` بس. السواق بتاع الـ commute بيشوف كمان `driverSharePiastres`. النسبة مابتطلعش لحد خالص. `BookingResource` وباقي الـ shapes بقت بتقرّر حسب **مين بيبص** (`SeatPriceView`) لأن نفس الـ payload بيقراه الطرفين.

  **العربية (F2-6، F2-7، PROF-26، PROF-28):** `approved_seats` (≥ 3، null لحد المراجعة)، `tier` (`standard`/`comfort`)، `has_ac` — الأدمن بيحطهم في مراجعة العربية في `/admin/drivers`. عربية من غير `approvedSeats` ماتقدرش تنشر (`VEHICLE_SEATS_NOT_APPROVED`)، وأي commute أو يوم مايعرضش مقاعد أكتر منها (`COMMUTE_SEATS_EXCEED_APPROVED`). البحث فيه `tier=comfort` والنتيجة فيها الـ badge (S-1).

  **الكاش بس (P-4):** `paymentType: online` بيترفض بـ `422 PAYMENT_TYPE_NOT_AVAILABLE` بدل ما يتقبل وعمره ما يتحصّل.

  **راكب → سواق (F1-7، F2-10، E6):** `initial-role` كان أصلًا بيضيف الـ capability، بس أضفنا `POST /account/capabilities/driver` المخصوص: idempotent، من غير OTP، مابيغيّرش `registered_role` ولا الـ mode اللي هي فيه. و`PATCH /account/preferences` بقى بيرجّع `publishedCommutesCount` عشان السواق اللي بيحوّل لراكب يتفكّر إن رحلاته المنشورة لسه شغالة.

- **2026-10-30** — **إلغاء رحلة ماشية، والبدايل — وقايمة اختبارات تانية ماكانتش في الحسبان.**

  البداية كانت سؤال: «F03 خلصت؟». رجعت للدوكيومنت نفسه بدل ما أعيد تأكيد كلامي، ولقيت **تلات حاجات**.

  **١. v5 بتطلب اختبارات في مكانين، مش مكان واحد.**

  كنت دقّقت قايمة **§258** (الـ١٢ concurrency) وخلاص. لكن فيه قايمة تانية في **§6 "Acceptance tests — required"** للراوت والخرايط، كمان ١٢ بالاسم والرقم. راجعتهم كلهم: **مغطيين فعلًا** في `NavigationRouteTest` و`SeatRequestPointsTest` و`CounterofferTest` و`ScheduleLockTest` — بس الخريطة ماكانتش بتوثقهم، وده بالظبط اللي الخريطة موجودة عشانه. بقت ٢٤ صف.

  🔴 **الدرس أعم من الحالة:** القايمة اللي بتقول «إيه الباقي» لازم تتقرا من المصدر كل مرة، لأن المصدر فيه أكتر من مكان بيطلب. تدقيق واحد في قسم واحد قال «كله تمام» وكان ناقص قسم كامل.

  **٢. `Cancel Active Trip` (v5 §123–125) ماكانش مبني.**

  `trips/{trip}/cancel` معناها «ألغي اليوم ده **قبل** ما يبدأ» وبترفض بعد البداية — وده صح. فالنتيجة إن سوّاقة عربيتها عطلت على المحور ماكانش عندها طريق مشروع تقفل بيه اليوم: تكمل بالعربية، أو تسيب الناس والنظام لسه بيقول إن الرحلة شغالة وحجوزاتهم مؤكدة.

  🔴 **التصميم كله في تفرقة واحدة:** اللي كانت في العربية واللي لسه مستنية على البوابة مش في نفس الموقف. اللي كانت راكبة → `ENDED_EARLY` **وحضورها بيفضل `PRESENT`**، لأن الجزء اللي رحته حصل فعلًا — ولو سجلناه إلغاء كنا بنمسح رحلة عملتها، ويوم ما الفلوس تمشي كنا بنمسح اللي عليها مقابلها. اللي ماركبتش → `CANCELLED_BY_DRIVER`. ومحدش عليه رسوم: v5 حاطة الرسوم والسجل على السوّاقة.

  ⚠️ **وهنا باج حقيقي كان مفتوح من الـAPI:** `AdvanceTripRequest` بيڤاليدت `status` بـ`Rule::enum` اللي بيقبل `cancelled`، والـstate machine كانت **بتسمح** بـ`preparing → cancelled` و`en_route → cancelled`. يعني ريكويست واحد عادي كان بيعلّم الرحلة واليوم «ملغي» وكل حجز عليها لسه بيقرا `CONFIRMED`، والمقاعد لسه محسوبة، ومحدش اتبلّغ. الـtransition كانت قانونية؛ مافيش حاجة كانت بتحلّ الناس. بقت مرفوضة من `AdvanceTripAction::execute` مع `error.fields.use` بيسمّي الendpoint الصح، والكتابة الوحيدة للستاتس ده بقت في `cancelled()` اللي الأكشن بينادي عليها **بعد** ما يخلّص كل الحجوزات.

  🔴 **وتعليق في الـenum كان غلط في العلاج مش في التشخيص.** كان مكتوب «مفيش `Cancelled` من `in_progress`» بحجة إن الإلغاء وناس في العربية بيسيبهم في نص الطريق بدون سجل إنهم سافروا. الحجة صح في الخطر وغلط في الحل: منع الـtransition مامنعش السوّاقة تسيب الرحلة، منع النظام **إنه يسجّلها** — و v5 طالبة السجل: رسوم، حدث reliability، واستئناف.

  `driver_abandoned_active_trip` بوزن **١٢**، أتقل حاجة في الليدجر، والنسبة سببها **فين بتسيب الناس** مش قد إيه كانت متعمدة: كل إلغاء تاني بيوصل واحدة لسه في بيتها؛ ده يقدر يسيبها في نص الطريق على طريق ماختارتهوش.

  **٣. البدايل (§126–128) — `GET /bookings/{booking}/alternatives`.**

  🔴 **مابتحجز حاجة.** v5 بتقولها مرتين، والسبب مش إجرائي: واحدة رحلتها لسه منهارة هي آخر حد المفروض يكتشف إنه اتحجزله في عربية غريب بالنيابة عنه. فالرد هو كروت البحث العادية، وطلب المقعد بعدها هو الفلو العادي بموافقة السوّاقة العادية.

  **القيمة كلها إن السيرفر عارف هي فين**، فمابتكتبش رحلة وهي واقفة على طريق. والمنشأ متدرّج بالترتيب اللي v5 بتقصده: مكان العربية المسجّل → آخر محطة وصلتها → نقطة لقائها المتفق عليها. و`AlternativeOrigin` بيرجّع **السبب** مع الإحداثي، لأن «رحلات تانية من هنا» و«رحلات تانية من محطتك» تعليقين مختلفين لواحدة بتقرر تمشي ولا تستنى. وأهمها `AGREED_PICKUP_UNVERIFIED`: **كانت راكبة ومافيش حاجة سجّلت لفين وصلت** — فالمنشأ تخمين، والرد بيقول كده صريح عشان الكلاينت يعرض الخريطة بدل ما يدّعي إننا عارفين.

  🔒 **ومافيش خطوة «إنت فين؟»** — v5 §129 بتمنع `Safe Stop` picker، وفورم بيسأل مكانها هو نفس الـpicker باسم تاني.

  **باج من عندي، لقطته في المراجعة قبل الكوميت:** أول نسخة من `CancelActiveTripAction` كانت بتقفل محطات الملاحة بكتابة `reached_at = now()` عليها، تقليدًا للخروج المبكر بتاع الراكبة. وده **بيكدب على العمود الوحيد في الجدول اللي مايتحسبش من جديد**: `reached_at` معناه «السوّاقة وصلت هنا»، و`BuildNavigationItineraryAction` بيحميه في كل rebuild عشان كده بالظبط — وتلات حاجات بتقراه كدليل على فين العربية وصلت: `DriverDelay` (حق الخروج ببلاش)، `CallEntitlement` (فتح رقم تليفون)، و`SuggestAlternativesAction` نفسه. فالنتيجة إن الإلغاء كان بيختلق محطة والـalternatives بترجّعها **كمكانها**. اتشال خالص: مافيش itinerary محتاج تنضيف في رحلة ملغية، ومحدش بينڤجت رحلة ملغية. والتست بقى بيثبّت `AGREED_PICKUP_UNVERIFIED` بدل ما يقبل الاتنين، وتست تاني بيثبّت `LAST_STOP_REACHED` في الحالة اللي العربية **فعلًا** وصلت محطة بعدها.

  ⚠️ **ورافيق مابيوزّعش رحلات، والرد مابيدّعيش غير كده:** البحث مابيرجّع غير أيام ماقامتش، فلرحلة اتوقفت ٨:٢٠ الرد الصادق غالبًا بكره مش عربية بعد خمس دقايق. ولستة مليانة برحلات ماتقدرش تلحقها كانت هتبقى إجابة **أسوأ**، مش أرحم.

  **اختبار واحد كان لازم يتكتب بالعكس:** عشر تستات في `AlternativesTest` كانت خضرا والـ`matched` فيها كلها صفر — يعني تنفيذ بيرجّع لستة فاضية للكل كان هيعدّي. فضفت الحالة اللي الملف موجود عشانها: سوّاقة تانية بنفس المسار، وبدايل حقيقية بترجع مع **العربية** على الكارت (v5 §444).

  **وتعليقين قديمين بقوا بيكدبوا** واتصلّحوا: راوت `receive-requests` و docblock بتاعه كانوا لسه بيقولوا «مافيش حاجة بتقرا الفلاج ده» بعد شغل الأسبوع اللي فات، والجايد كان بيقول إن الرحلة الماشية بتتقفل من `POST /trips/{trip}/status`. كومنت بيقول لحد إن فلاج ميّت أخطر من إن مافيش كومنت: بيشجّعه يحذفه.

  **الحصيلة:** ١٧ تست لـ`CancelActiveTripTest` + ١١ لـ`AlternativesTest`، والجايد والـOpenAPI لقطوا الendpointين الجديدين وعدد الـendpoints (١٧٠) زي ما المفروض.

- **2026-10-30** — **طلبات وسط الرحلة، وتدقيق الـ١٢ اختبار.** ⚠️ الإدخال ده كان بيقول «وبكده F03 خلصت» وده كان غلط: التدقيق كان على قسم واحد من اثنين، وبندين من الـpolicy overrides ماكانوش مبنيين — شوف الإدخال اللي فوق.

  **١. نموذج الـreachability — اللي v5 بتسمّيه ومابتعرّفوش.**

  🔴 **محسوب مش موقوت.** حاجتين مقيستين: العربية عدّت محطتها؟ (بإسقاط موقعها ونقطتها على مسار السائقة ومقارنة `progressAlongRoute`) · والانحراف لسه يسع قبل الوصول الموعود؟ (بقياسه على الـslack الفاضل، ولو مافيش وعد يبقى حد الانحراف اللي السائقة اختارته).

  و v5 بتمنع حد زمني **مرتين**، والسبب باين في الاتجاهين: الساعة كانت هتقفل الطلب على عربية ماشية ببطء خمس دقايق من بوابتها، **وتسيبه مفتوح** على عربية عدّت شارعها خلاص.

  **وبيرد "لأ" لما مايعرفش** — مافيش مسار، مافيش موقع: قراءة الصمت الأمينة إننا مش عارفين العربية فين، والمقعد المعروض على الأساس ده مشوار يمكن ما يجيش.

  **٢. 🔴 وباج في نسختي الأولى، اختبار كشفه.** كنت بقرا `trip_locations` — واللي sweep بيكتبه كل ٣٠ ثانية. فالجدول متأخر، والنتيجة إن الكلاس كان بيرد `position_unknown` في **أول نص دقيقة من كل رحلة** — وهي بالظبط اللحظة اللي حد بيسأل فيها. بقى بيقرا نفس المصدر اللي الخريطة الحيّة بتقراه.

  **٣. عمود مش جدول.** v5 بتقول "separate" واللي بتوصفه منفصل هو **الشيت** على شاشة السائقة مش الكيان: كل حاجة الطلب ده محتاجها الـseat request شايلها أصلًا (النقطتين وتحققهم، مسار الموافقة، ساعة الانتهاء، الـcounteroffer، الحجز). جدول تاني كان معناه **مسار موافقة تاني**، ويوم ما يختلفوا يبقى اللي بيتسيّب عليه الناس هو الأضعف في الفحوصات.

  **٤. والتلات دقايق محروسة بقراءة `expires_at` عند الموافقة** مش بالثقة في الـstatus. الـsweep كان ماشي مع الـroll اليومي — صح وقت ما كل النوافذ ٤٨ ساعة — فكان فيه فترة طويلة السائقة توافق فيها على طلب اتقال لصاحبته إنه انتهى. والـsweep بقى كل دقيقة كمان، **بس ده صدق العرض مش القاعدة**: لو مااشتغلش يخلّي الشيت غلط، عمره ما يخلّي طلب منتهي قابل للموافقة.

  **٥. ونفس الـsweep بيقفل العروض اللي العربية عدّت صاحبتها** (اختبار v5 المطلوب رقم ٤) كـ`INELIGIBLE` مش `CLOSED` — المقعد لسه موجود، هي بس بطّلت تتأهّل له.

  ⚠️ **وسلوك طلع وأنا بكتب الاختبار:** على رحلة ماشية، اليوم المليان **بيترفض مش بيتحطّ في قائمة انتظار**. ودي النتيجة الصح: مكان في طابور لعربية بتعدّي دلوقتي مالوش معنى — الصبحية بتخلص بعد ٤٠ دقيقة — و v5 بتوصف الطلب ده كحاجة السائقة تقبلها *"if feasible"* مش كتيكت دور.

  **٦. وتدقيق الـ١٢ اختبار اللي v5 بتطلبها بالاسم.**

  مشيت على الـ١٢ واحد واحد: **١١ متغطّيين** باختبارات مكتوبة في مكان السلوك، و**واحد ناقص** — رقم ٤ (العرض بيفضل مفتوح بعد القيام ويتقفل لما الركوب يبقى مش قابل للوصول). ودي **كود أنا كاتبه بنفسي ومانختبرش** — اتكتب له اختبارين.

  وعشان الرابط ماينكسرش بالساكت، نزل `tests/Feature/V5RequiredTestsTest.php`: **خريطة مش تنفيذ تاني**. إعادة اختبار الـ١٢ هنا كانت هتعمل مجموعة تانية تـdrift عن الأولى، ويوم ما يختلفوا محدش فيهم يستاهل الثقة. اللي بيعمله هو إنه **بيمسك الرابط**: كل سطر بيسمّي اختبار حقيقي، والحارس بيتأكد إنه لسه موجود. فتعديل اسم اختبار أو حذفه مع الفيتشر بيكسر الحارس بدل ما يسيب مطلب من v5 بلا دليل.

  ⚠️ ومابيأكّدش إن الاختبار **بيعدّي** — السويت بتعمل كده. خريطة بتعيد تشغيل أهدافها كانت هتضاعف أبطأ اختبارات السويت مقابل صفر معلومة.

- **2026-10-30** — **الاستئناف بقى يتقدّم، وبند في قايمة "الناقص" طلع مبني من شهر.**

  **١. تقديم الاستئناف (v5 §115: الحظر بييجي `"with appeal"`).**

  🔴 **النتيجة كانت قابلة للتخزين من يوم ما السجل اتبنى — ومحدش كان يقدر يكتبها**، لأن مافيش طريقة تقدّم بيها. استئناف مش قادر يتقدّم **مش استئناف**، ورقم يقدر ينهي حساب من غير طريقة ترد عليه هو بالظبط اللي v5 بتعلّق عليه الكلمة.

  فالسؤال والجواب بقوا **عمودين منفصلين** بقصد: `appealed_at`/`appeal_reason` بتاعتها، و`reversed_*` بتاعة المراجع — وواحد بس منهم بيغيّر اللي الدرجة بتقوله.

  ⚠️ **والتقديم مابيغيّرش حاجة لوحده**، ونفس حجّة التنبيه المتعترض عليه: لو مجرد السؤال بيوقّف النتيجة، كل حدث كان هيتعترض عليه كإجراء روتيني والدرجة عمرها ما كانت هتعني حاجة. اللي التقديم بيضمنه هو إن **حد لازم يبص**، وإنها **تعرف القرار**. و`stillCounts: true` راجعة في الرد عشان دي أكتر حاجة ممكن تتفهم غلط.

  **والقبول بيعكس مش بيمسح** — الصف يفضل مقروء بوزنه وسببه: ده اللي بيخليها تقدر تورّي إنها اتبرّأت، واللي بيخلّي مراجع بعدين يشوف إن الأول غلط.

  🔒 **وملاحظة المراجع مابتتبعتلهاش.** مكتوبة للمكتب — ممكن تسمّي عضو تاني أو تنقل كلام سائقة أو تسجّل حاجة في تحقيق — فهي بتعرف **النتيجة** والدعم يشرح الباقي.

  ⚠️ **وشاشة المراجع مش مبنية، و v5 هي اللي بتقول ماتبنيهاش دلوقتي:** §275 حاطّة **"admin UI"** في بند *"implement durable states/hooks, not speculative behavior"*. فالـActions موجودة ومختبَرة والمكتب يقدر يتصرف، والصفحة بتنزل مع Phase 12. **١١ اختبار** في `tests/Feature/Reliability/AppealTest.php`.

  **٢. 🔴 وبند في قايمة "الناقص" طلع مبني — وملاحظتي عنه كانت بايتة.**

  كنت مسجّل: *"تغيير وقت القيام بعد قفل ١٦ ساعة — مش مبني، بيفترض قدرة تعديل غير موجودة"*. ده كان **صح يوم ما كتبته** وبطّل يبقى صح يوم ما نزل فلو الموافقة الجماعية (2026-10-20).

  والحقيقة إن **القفل عمره ما منع الاقتراح**: هو بيحرس الحجوزات الجديدة وتغييرات نقطة الركوب، وجدول رحلة منشورة ماكانش قابل للتعديل المباشر من الأصل — فالاقتراح كان **الطريق الوحيد** وماكانش مقفول جوّه النافذة.

  فمشيت على §95 بند بند والستة كلهم متحققين: الاقتراح بعد القفل ✅ · الموافقة الجماعية ✅ · اللي بيتأكّد والاقتراح معلّق لازم يوافق ✅ · الجدول الأصلي بيفضل المرجع لحد الإجماع ✅ · **الاقتراح بينتهي عند وقت القيام الأصلي** ✅ (`expiryFor` بترجّع `departure_at` أصلًا) · والشات مش موافقة ✅.

  🔴 **بس الخطر إن الستة متحققين "بالصدفة"** — بتلات ميكانيزمات كل واحدة اتبنت لسببها، ومافيش حاجة مكتوبة إن §95 بتعتمد عليهم. فأي تعديل في أي واحدة كان هيكسر قاعدة محدش كتبها. **٦ اختبارات** في `tests/Feature/Commute/PostLockDepartureChangeTest.php` بتكتبها.

  **والدرس:** قايمة "الناقص" نفسها محتاجة تتحقق مش تتقرا — بندين من اللي عدّيتهم للمستخدم كـ"ناقص" كانوا إما مبنيين أو مش ناقصين بالشكل اللي وصفته.

- **2026-10-30** — **عدّادا التنبيهات — والفرق بين "تتسجّل" و"تتقال".**

  v5 §239 و§10.

  **١. 🔴 التسجيل والإبلاغ خطوتين، والمسافة بينهم هي الفيتشر نفسه.** التأخير معروف لحظة ما السائقة تدوس `Picked Up` — العربية استنت، فيه timer شغّال، وهي رِكبت. بس v5 **بتمنع** الكلام فيه وقت الرحلة، والسبب مش لياقة: ده معناه إنك بتقول لست إنها أخّرت الناس **وهي قاعدة في العربية جمبهم**، ومش هتقدر تنزل لأربعين دقيقة. فالصف بيتكتب دلوقتي و`delivered_at` بتفضل null لحد ما رحلتها تخلص.

  ومنعته من الباب التاني كمان: التنبيه **غير المسلَّم مش بيظهر في قايمتها** — عرضه هناك كان هيبقى نفس الرسالة من شباك مختلف.

  **٢. 🔴 وعدّادين، لأن v5 بتقول نصًّا ماتخلطهومش.** وده مش شكلي — الأرقام مختلفة: التأخير بياخد **تنبيهين** قبل ما الرسوم تبقى ممكنة، والرحلة الفايتة بتاخد **واحد**. ودول مش درجات لنفس الحاجة: اللي خلّت العربية تستنى تلات دقايق ضايقت أربع ناس، واللي ماجاتش خلّت المشوار بلا معنى للأربعة والسائقة سـاقت لرصيف فاضي.

  **وجدول واحد بـ`kind`** مش جدولين: جدولين كانوا هيـdrift لشكلين ومسارين اعتراض وطريقتين عدّ، والجدول الواحد بيخلّي الفرق **عمود حد يقدر يقراه**.

  **٣. ودي مش درجة الموثوقية**، وv5 بتوصفهم منفصلين عشان كده. الدرجة **مجموع** جوّه نافذة بيروح لمراجعة شهرية؛ ده **اللي بيتقال لها فعلًا**: "تنبيه أول"، وبعدين الرسوم تبقى ممكنة. واحد من غير التاني معناه إما رسوم محدش شافها جاية، أو تنبيه مالوش معنى تراكمي.

  **٤. و`ordinal` متخزّن مش محسوب** — ودي نفس حجّة `reliability_events.weight`: هو **سجل اللي اتقال لها**، مش عدّاد حيّ. لو تنبيه أقدم اتلغى بالاعتراض بعدين، الجملة اللي قرأتها تفضل صح عن اللحظة اللي قرأتها فيها. والوضع الحالي بيتعدّ من الصفوف اللي **لسه قايمة** — سؤال تاني بيتسأل لوحده. والتنبيه الملغي **بيفضل مقروء**: مسحه كان هيسيبها مش قادرة تورّي إنها اتبرّأت.

  **٥. 🔒 والاعتراض مابيوقّفش التصعيد.** لو كان بيوقّفه، كل تنبيه كان هيتعترض عليه كإجراء روتيني والعدّاد عمره ما كان هيوصل لحاجة. بيفضل قايم لحد ما مراجع يلغيه.

  ⚠️ **ومافيش مبلغ في أي مكان** — `fee_eligible` علم وبس. v5: *"amount not shown until Payments rules"*، وسياسة الإلغاء لسه مؤجّلة، فرقم هنا كان هيبقى اختلاق لأكتر حاجة v5 حاذرة من ذكرها.

  **وحاجة الاختبار كشفها:** حطّيت التسليم في `DropOffPassengerAction` بس — ونسيت `CompleteTripAction`. يعني تنبيه على ست السائقة ماداستلهاش `Dropped off` كان **هيستنى للأبد**، والسائقة اللي بتقفل الرحلة كلها في الآخر هي **الحالة العادية** مش الاستثناء.

  **١٧ اختبار** في `tests/Feature/Trip/MemberWarningsTest.php`، و**٤٠٠ اختبار** في `tests/Feature/Trip` و`tests/Feature/Booking` عدّوا بعد الربط.

- **2026-10-28** — **نطاق الـswitch المتكرر: `switchScope` — وبدّلت تاريخ واحد بالتزام كامل.**

  v5 §150 و§187 و§231، واختباراها المطلوبين ٥ و٦.

  **الفرق مش فلتر على صفوف** — هو فرق في **اللي بتتخلّى عنه**، وواحد بس من الاتنين الاستنى يقدر يرجّعه. `this_date` بتكلّفها صبحية. `all_future_weekdays` بتكلّفها **مقعد دائم في عربية حد** وتجيب لها **صبحية واحدة** مقابله — لأن العرض لـoccurrence واحدة، فمافيش تنفيذ ممكن يغطّي شهر بصدق، و v5 §231 بتقول نصًّا إن سعة البديل **غير مضمونة** في أيام هي ماأكّدتهاش.

  فالتنفيذ الأمين هو إنه يعمل اللي هي طلبته **ويبلّغ بالتكلفة**، مش يدّعي إن الرحلة الجديدة هتغطّي الباقي. فالرد بقى فيه `meta.releasedDates` — التواريخ اللي ضاعت، جاية من **النداء اللي ضيّعها** مش من مقارنة شاشتين.

  **١. 🔴 والقفل هو أخطر حاجة في الشريحة.** `AcceptSeatOfferAction` بيقفل `$tripIds` بترتيب id من الأصل — عشان راكبتين بيبدّلوا في اتجاهين متعاكسين بين نفس اليومين ماتقفلش كل واحدة اللي التانية محتاجاها. الأيام المتكررة **انضمّت لنفس المجموعة المرتّبة** قبل الترانزاكشن، **مش** قفل تاني وهي بتتفرّج: جولة قفل تانية وسط الترانزاكشن معناها ترتيب مافيش حاجة تمشي عليه — وده بالظبط اللي بيحوّل الطابور ده لـdeadlock.

  **٢. وبترجّع `SeatAcceptance` مش `Booking`.** عملية بتعمل أكتر من حاجة لازم تقدر تحكي عملت إيه — والـ`Booking` لوحده بيقول اللي هي ماسكاه دلوقتي، مش اللي سابته. التغيير كلّف call site واحد (الـcontroller)؛ كل الاختبارات بترمي النتيجة أصلًا.

  **٣. وكل الأيام المستقبلية مش نفس يوم الأسبوع.** اللي بتسيبه **ترتيب دائم** مش عادة يوم تلات، والفلتر على يوم الأسبوع كان هيسيبها ماسكة باقي رحلة هي خرجت منها خلاص.

  **٤. وقائمة الانتظار بتتقاس على قد اللي سابته** — §150 بتطلبها بالنص: `this_date` بترجّعها للصبحية الواحدة، و`all_future_weekdays` بترجّعها **للنمط كله** (بدون يوم مسمّى، وهو الشكل اللي الفان-أوت بيعتبره "أي يوم من الرحلة دي"). عضوية مثبّتة على التلات اللي حصل إنها بدّلته عمرها ما كانت هتعرض عليها الأربع اللي ضاع كمان. **ومرة واحدة** مهما حرّرت صبحيات — التكرار كان هيحطّها في نفس القائمة أربع مرات ويعيد ترقيم الطابور حواليها.

  ⚠️ **والحالة المختلطة لسه مش مبنية بقصد:** v5 §275 حاطّة *"recurring switch for dates with mixed availability"* في خانة اللي لسه مش محدَّد. فالنطاق ده **كلهم أو ولا واحد**، وselector لكل يوم أسبوع كان هيبقى تخمين لقاعدة مش مكتوبة.

  **١١ اختبار** في `tests/Feature/Booking/RecurringSwitchScopeTest.php`، و**٢٩ اختبار switch موجودين عدّوا من غير تغيير** — النطاق الافتراضي هو السلوك القديم بالحرف.

  **وفخ في الـfixture يستحق يتكتب:** ماقدرتش أعمل أربع طلبات ليوم واحد على نفس الرحلة — الراكبة لها **طلب مفتوح واحد** لكل رحلة (`BOOKING_ALREADY_REQUESTED`). والشكل الصح أصلًا أصدق: **طلب متكرر واحد** بـmask، بيتوافق عليه فيطلّع حجز لكل يوم ملتزمة بيه — وده بالظبط موضوع الاختبار.

- **2026-10-27** — **تلات أسئلة كنت بسألها للمستخدم، واتنين منهم كان لهم إجابة واضحة في v5. وده غلط مني.**

  المستخدم سأل: *"الأسئلة اللي بتسألها دي هل ملهاش إجابة واضحة في f03؟"* — وتحققت، والإجابة **لأ**.

  **١. تقييد البلوك — §248 جاوبت بالنص:** *"block only after shared trip and only after upcoming shared confirmed bookings canceled"*. ده **قرار مكتوب** مش سؤال. والقاعدة الملزمة عندنا: لو المستند بيخالف الواقع **اشرح الفرق واختار الأأمن** — مش اسأل.

  فالمخالفة اتسجّلت في docblock بتاع `BlockUserAction`، والحجّة اللي بتخلّي رفضها **أأمن** مش بس ألطف: 🔴 **البلوك عندنا مابيدّعيش إنه بينهي ترتيب قايم.** الشرط التاني في v5 شكله حرس ضد "البلوك كإلغاء" — تبلوكه فالحجز يختفي — وده **مستحيل** هنا من الأصل: البلوك بيغيّر المطابقة المستقبلية بس في الاتجاهين، وبيسيب كل مقعد مؤكّد مكانه. فالخوف اللي القاعدة بتعالجه مابيحصلش، والتمن اللي بتفرضه بيتدفع ببلاش. والشرط الأول (*"after shared trip"*) كان معناه إن ست **مش قادرة** تبلوك حد ضايقها في **شات طلب المقعد** — والمكان اللي غريب يقدر يقول فيه حاجة مش مريحة لأول مرة يبقى المكان الوحيد اللي مش قادرة تتصرف فيه.

  **٢. الاتصال — §247 و§426 جاوبوا، وأدق مما كنت فاهم:** *"Driver call icon appears **only for next passenger to pick up and after trip starts**; passenger call icon **from booking acceptance**. Call opens device dialer."*

  وأهم من كده: **مافيش تعارض** مع موقف المشروع من الأرقام. الـBible بتمنع `phone_e164` في أي **public** API response، و v5 §256/§281 بيمنعوا تسريب تليفون لـ**unrelated** users. الاتنين بيمنعوا نفس الحاجة، و v5 بتحدد بالظبط مين الشخص **المرتبط** وفي أي لحظة. فدي كانت **شغل مش مبني**، وأنا قدّمتها كسؤال منتج.

  فنزلت: `GET /bookings/{booking}/call`. 🔒 **endpoint مش حقل** — الحجز بيتقرا في قوايم ويتخزّن في الكاش ويتسجّل في البروكسيات، فرقم جواه كان بيتكشف لكل ده بدل الشخص اللي دوس. وكل كشف بيكتب `phone_number_disclosed` في السجل الأمني بيقول مين خد تليفون مين. والبوابتين غير متماثلتين زي ما v5 بتحدد، والنتيجة إن **سائقة عندها خمس حجوزات مؤكّدة ماتاخدش خمس أرقام للأسبوع**: "اللي جاية عليها" محسوبة من مسارها نفسه — أول نقطة ركوب ماوصلهاش — فالرقم بيتاح في اللحظة اللي هي فعلًا بتقرب من حد وبيقفل أول ما تركّبها.

  ⚠️ **والرقم مش مقنّع**، لأن v5 بتقول الاتصال بيفتح dialer الجهاز. التقنيع محتاج مزوّد اتصالات، و v5 مؤجّلة التكامل ده — فالكشف مضيّق بالبوابتين ومسجّل، ودي النسخة الأمينة من "لسه مش مقنّع". وسجّلت الاستثناء في `PrivacyGuaranteesTest` نفسه، لأن الوعد المكتوب هناك *"hidden from other members — always"* ولازم القارئ يعرف إن له **باب واحد** بالشكل ده.

  **٣. `cancellationRate` — دي الوحيدة اللي فعلًا مالهاش إجابة في F03.** grep على v5 رجع **صفر**، و§275 بتحطّ "review/on-time metrics" في خانة اللي لسه مش محدَّد. فهي بقايا من `user_stats` في الـERD.

  **واتشالت مش اتحسبت**، لسبب بقى صحيح بس بعد ما درجة الموثوقية نزلت: 🔴 **المعدل الواحد بيخلط الدورين** اللي كل تصميم الموثوقية قايم على فصلهم — سائقة بتلغي صبحية وراكبة ماجاتش فشلين مختلفين، ورقم واحد فوق الاتنين مش بيجاوب ولا واحد. و`GET /account/reliability` بيجاوبه صح: لكل دور، جوّه نافذة، وكل حدث وراه، واستئناف يقدر يعكسه. وأداتين لسؤال واحد في الآخر بيحكوا حكايتين — ودي كانت الأداة اللي **مافيش ولا داتا وراها** (ولا job ولا Action ولا شاشة أدمن كتبت العمود ولا مرة). الأعمدة سايبها دلوقتي — شيلها migration لوحده ومافيهاش داتا تتفقد — بس محدش بيقراها.

  **١١ اختبار** في `tests/Feature/Trip/CallTheOtherPartyTest.php`.

- **2026-10-27** — **سلّم تأخير السائقة: الصبحية اللي عمرها ما قامت بقى لها نهاية.**

  v5 §240: *"+1m reminder; +5m passenger warning; +10m violation/escalation; +20m auto-EXPIRED only if never started. If started at +12m, remains IN_PROGRESS; existing violation remains."*

  **قبلها:** مافيش حالة `Expired` على الرحلة خالص، ومافيش أي كنس. يعني المقعد كان يفضل `confirmed` **للأبد** على صبحية عمرها ماحصلت — فقايمة رحلاتها بتدّعي مشوار ماركبتوش، وسجل السائقة مافيهوش ولا حرف، ومحدش بيقول للست الواقفة في الشارع إن السائقة ماقامتش أصلًا.

  **١. كل درجة بتشتغل مرة واحدة، والتسجيل في أعمدة.** الكنس بيجري **كل دقيقة** — فـ"أنا حذّرت أصلًا" لازم تكون **واقعة** مش حسبة. و🔴 **لو حسبتها من الـinbox كانت هتشتغل النهاردة وتكسر بعد تسعين يوم**: الـretention بتمسح الصف، وأول ما يتمسح الكنس يحذّر الناس تاني على صبحية من فصل فات. والأعمدة كمان بتجاوب سؤال الدعم: "هي ليه ماوصلهاش التحذير؟" — وده سؤال الإجابة المحسوبة بتخمّنه.

  **٢. 🔴 ومافيش حدث موثوقية عند درجة الـ+10 — وده قرار مش سهو.** الدرجة بتاعة v5 اسمها "violation/escalation" والحركة الواضحة هي غرامة ثابتة. بس **الدرجة بتقيس الضرر على الناس، والضرر هنا لكل راكبة**: فالأحداث اللي بتتسجّل عند الانتهاء (واحد لكل حجز) هي اللي شايلة التكلفة. غرامة ثابتة عند +10 كانت:

  - هتحاسب سائقة على إنها ماسـاقتش **خميس محدش حجزه** — والصبحية اللي محدش حجزها ماضرّتش حد.
  - وهتحاسب **أربع مرات على فشل واحد** في يوم فيه تلات راكبين.

  واختبار بيثبّت الأولى: يوم فاضي بيتكنس ويبقى `Expired` و`reliability_events` بتفضل **صفر**. وإنها اتأخرت من الأصل محسوبة أصلًا، لوحدها، في `onTimeRate`.

  **٣. والجملة الأخيرة في v5 مامحتاجة كود** — ودي تستحق تتكتب لأن شكلها محتاج: *"If started at +12m, remains IN_PROGRESS; existing violation remains"*. الكنس بيبص على الأيام اللي **مابدأتش** بس، فالبداية بتشيل اليوم من متناوله؛ ومافيش حاجة بتصفّر ختم. النصّين بيطلعوا من **شكل** التصميم مش من قاعدة حد لازم يفتكرها. واختبار بيبدأ الرحلة عند +12 ويكنس عند +25 ويتأكد إن الختم زي ما هو.

  **٤. وحاجة التصميم اتغيّر بسببها وأنا بختبر:** صفوف `attendance` بتتكتب **عند بداية الرحلة** — فاليوم اللي عمره مابدأ **مالوش ولا صف**. يعني `DriverNoShow` ماكانش فيه حاجة يتكتب عليها، و**واقعة إن ست وقفت ومحدش جه ماكانت بتتسجّل في أي مكان**: الحجز بيقول المقعد انتهى وبس.

  فالانتهاء بقى **بيعمل** الصف لو مش موجود (`firstOrNew` على booking id زي `StartTripAction`، والـid هو نفسه الـprimary key فمستحيل صف تاني). والصف اللي حد قرره خلاص بيتسيب زي ما هو — الحالة الوحيدة اللي تستحق تتكتب فوقها هي `pending`، ومعناها محدش قرر، والصبحية دي **اليوم نفسه** هو اللي قرر.

  **٥. ونفس حالة الحجز بتاعة الخروج اليدوي** (`ExitedDueToDriverDelay`) بقصد: النتايج **لازم** تكون متطابقة، وطريقة إن مسارين يفضلوا متطابقين للأبد هي إنهم ياخدوا **حالة واحدة** مش اتنين حد لازم يمشّيهم ورا بعض. وعمود السبب بيفرّق: `trip_expired` للكنس و`not_started` لما هي تدوس. واختبار بيثبّت إن اللي خرجت بنفسها **ماتتحسبش مرتين** على السائقة.

  **١٥ اختبار** في `tests/Feature/Trip/DelayLadderTest.php`، و`trips:sweep-delays` اتضاف لـ`BackgroundWorkTest` — من غيره الكنس مابيجريش ومافيش حاجة بتبلّغ.

- **2026-10-24** — **السائقة ماجاتش: تسيب الرحلة من غير ما تدفع — وباج كان مستنّي اليوم اللي الرسوم تتفتح فيه.**

  v5 §241: *"Passenger can exit without fee if driver hasn't started by departure or missed agreed pickup."*

  🔴 **هي أصلًا كانت تقدر تلغي — الزرار موجود.** اللي كان بيكلّفها: غرامة إلغاء، وسطر في تاريخ الإلغاءات اللي أي سائقة جاية بتقراه قبل ما تقرر تشيلها، وعلامة على سجل موثوقيتها — **كل ده على صبحية حد تاني بوّظها**. التلاتة بقوا على السائقة، والحجز بقى له **حالة خاصة** عشان مافيش حاجة منهم تتقرا كأنها قرارها: `ExitedDueToDriverDelay`.

  **ومش `cancelled_by_passenger` ومش `cancelled_by_driver`** — الاتنين كذب أصغر مما شكله: الأولى بتحاسب ست على تأخير حد تاني، والتانية بتبلّغ عن إلغاء **ماحصلش** (السائقة ماألغتش، هي **اتأخرت**، ودي فشل تاني له سجله).

  🔒 **والأحقية قرار السيرفر، مش دعوى العميل.** `delayed: true` في الـbody كان هيبقى إلغاء مجاني لمجرد الطلب — والتمن بيدفعه سائقة كانت في معادها. واختبار بيبعت `delayed: true` + `driverDelay: not_started` + سبب مكتوب، والرد 409.

  **وشرطين، الاتنين وقائع مش تقديرات — والقيد ده هو اللي شكّل التاني:**

  - `not_started`: القيام فات والرحلة مابدأتش. **ومافيش مهلة، بقصد** — المهلة هنا كانت هتبقى المنصّة بتحدّد الست تستنى في الشارع قد إيه. ومافيش حاجة بتحصل أوتوماتيك: دي بتبقى **اختيارها** بس، وهي حرّة تستنى.
  - `passed_your_stop`: 🔴 v5 بتقول `"missed agreed pickup"` — **ومافيش في النظام كله وقت ركوب متفق عليه**. الحجز شايل **مكان** متفق عليه، والوقت الوحيد المرتبط بيه هو ETA المزوّد، وبيتعاد حسابه كل ما النقط تتغير. اعتبار التقدير ده التزام معناه إننا نقول لسائقة إنها كسرت وعد عمرها ما وعدت بيه. فالسؤال اللي بنسأله هو اللي الداتا تعرف تجاوب عليه بأمانة: **العربية عدّت عليها؟** محطة بعدها اتوصلها ومحطتها لأ. دي **تسجيل** إنها اتخطّت، مش تنبؤ بميعاد.

  **٢. والباج اللي لقطته وأنا بقرا:** `CancelBookingAction::cancel()` كان بيكتب غرامة الإلغاء من الـconfig **مهما كان اللي ألغى ومهما كان السبب** — يعني ست السائقة ألغت مقعدها، أو أوقفت الرحلة، أو بدّلت العربية: كلهم كانوا بياخدوا غرامة إلغاء **عليها**.

  ⚠️ **ومش ظاهر لأن الرقم `0` حاليًا.** يوم ما حد يحطّ رقم حقيقي، كان هيشتغل على الناس الغلط فورًا. و v5 صريحة إن خطأ السائقة مابيكلّفش الراكبة حاجة، و**تلات مسارات من الأربعة** في الكود كانوا أصلًا بيكتبوا صفر بقصد (`SwitchReason::chargesPassenger()` · `CancelTripDayAction` · `EndBookingEarlyAction`) — ده كان الرابع، والوحيد اللي بيقرر بالـconfig بدل ما يقرر بمين غلط. واختبارين بيثبّتوه: الغرامة بتبقى صفر لما السائقة تلغي، وبتفضل بقيمتها لما هي تلغي بنفسها (يعني الإصلاح مابطّلش الرسوم).

  **١٤ اختبار** في `tests/Feature/Trip/DriverDelayExitTest.php`. وحالة reliability جديدة `DriverLateCausedExit` بوزن ٨ — مع إلغاء مقعد بالظبط، لأن من ناحية صبحية الراكبة الاتنين نفس الحدث (مافيش مشوار ولازم تلاقي واحد حالًا)، والفرق إن ده سيّبها واقفة في الشارع لحد ما تعرف.

- **2026-10-24** — **`Receive Requests During Ride` — وقرار نشر switch محدش بيقراه.**

  v5 §8 و§9 وجدول الـAPI: *"`PATCH /driver/commutes/{id}/receive-requests` — Default true; per occurrence"*.

  ⚠️ **ومافيش حاجة بتقراه لسه.** طلب المقعد وسط الرحلة اللي بيحكمه **مش مبني**: v5 سايبة أصعب حاجة فيه مفتوحة — *"on active trip, reachability depends on actual route progress and predicted ETA"* — وبناء الـflow كان معناه **اختلاق** الموديل ده. و v5 نفسها في بند الـout-of-scope بتقول: *"implement durable states/hooks, not speculative behavior"*، وده بالظبط اللي نزل.

  🔴 **وده مش بيعارض القرار اللي أخدته في الـoutbox** (ماعلنتش enum cases محدش بيبعتها). الحالتين بيفشلوا في اتجاهين **متعاكسين**:

  - نوع حدث محدش بينشره **بيوعد**: بيقول للعميل استنى حاجة عمرها ما بتيجي.
  - الـswitch ده **مابيوعدش بحاجة**: هو بيسجّل إجابة السائقة على "ينفع حد يسألني وأنا في الطريق؟"، والـdefault **أيوه** — فحالة كل سائقة المتخزّنة هي أصلًا السلوك اللي هي شايفته. الإجابة الوحيدة اللي ممكن تتكسر هي "لأ"، وهي مستحيل تتكسر وماحدش بيسأل. **بالعكس:** لو "لأ" اتجمعت أول مرة يوم ما الفيتشر ينزل، أول طلب وسط الرحلة كان هيوصل لسائقة **رافضة الطلبات دي أصلًا** في نسخة قبل كده.

  **و"per occurrence" زي ما v5 قالت** — مش per commute: إنها تقدر تاخد راكبة زيادة بيعتمد على **الصبحية دي** (مين راكب، هي متأخرة قد إيه، وصلت فين)، وswitch على مستوى الرحلة كان هيخلّيها تجاوب على خميس هادي بناءً على تلات سيئة.

  🔒 **وقرار صغير في الـpayload يستحق يتكتب:** حطيته الأول في `ScheduledTripResource` — وده الشكل اللي **بيتحشر جوّه الحجز**، فالراكبة كانت هتشوفه. قرار السائقة إنها تتقاطع ولا لأ إعداد تشغيلي بتاعها ومافيش شاشة راكبة محتاجاه. فنزل على **مسار الملاحة بتاع السائقة بس** (اللي §9 حاطّة الـtoggle عليه)، وفي رد الـPATCH نفسه. واختبار بيثبّت إنه **مش** في `GET /bookings/{id}`.

  **٨ اختبارات** في `tests/Feature/Trip/ReceiveRequestsToggleTest.php` — وكلها عن إن إجابتها **متخزّنة ومحميّة ومقروءة**، مش عن إن حاجة بتطيعها. والاختبار نفسه بيقول كده.

- **2026-10-24** — **الشات على طلب المقعد — المحادثة اللي بتحدّد الحجز وماكانش لها مكان تحصل فيه.**

  v5: *"No Messages tab; chat scoped to request / booking / waiting-list"*. والشات كان محتاج **حجز مؤكّد**، يعني أهم محادثة في الـflow كانت مستحيلة: السائقة اللي بتدرس الطلب مش قادرة تسأل "ينفع تكوني عند البوابة التانية؟"، والراكبة مش قادرة تسأل **أي حاجة** عن العربية اللي هي على وشك تركبها. الاتنين كانوا بيقرروا على ورقة.

  **١. Action واحد بدوّرين، مش Action تاني — والشكل ده هو الموضوع.** Action تانٍ للـthread بتاع الطلب كان **هيـdrift** في الآخر، والنص اللي هيـdrift هو بالظبط النص اللي بيسلّم رقم تليفون أو رسالة من حد متبلوك. فالمسارين بيتقابلوا في `deliver()`، وكل حاجة بتحمي محادثة قاعدة هناك.

  🔴 **وغلطة لقطتها في نفسي وأنا بعمل الـrefactor:** نقلت فحص الـblock جوّه `deliver()` وخلّيته بيرمي `ChatNotOpen` **فاضية**، بينما الشباك المقفول بيرمي واحدة فيها `opensAt`/`closesAt`. يعني بقى **ينفع تفرّق بينهم** — وده بالظبط اللي الكومنت فوقه بيقول إنه ممنوع: "مينفعش تكلّمها لأنها بلوكتك" معناها إنك بتقوله إنها بلوكته. الحل إن الـrefusal بتتبعت كـclosure من كل door، فالرد بيبقى **حرف بحرف** نفس رد الشباك المقفول.

  **٢. والـthread ده مالوش شباك خالص.** مفتوح طول ما الطلب **سؤال حيّ**: `Pending` · `Counteroffered` · `Waitlisted`. وكل واحدة فيهم ليها سبب:

  - `Counteroffered` هو **أسوأ وقت ممكن تقفله**: عندها قرار على نقطة هي ماختارتهاش، والشخص الوحيد اللي يقدر يشرحها هو اللي اقترحها.
  - `Waitlisted` قائمة الانتظار **علاقة مش تيكت دور** — السائقة وافقت عليها أصلًا كحد تشيله.

  🔒 **والرفض بيقفله:** السائقة اللي قالت لأ قالت كل اللي عليها، وقناة بتعيش بعد رفضها بتبقى طريقة تكمّل كلام مع حد **رفض يشيلك**. والتاريخ يفضل **مقروء** — اللي اتقال دليل، وهو بتاعها هي كمان.

  ⚠️ والطلب **المقبول** بيقفل الـthread كمان ومافيش فراغ: القبول بيعمل حجز، وthread الحجز هو مكان الكلام عن الرحلة.

  **٣. والـreport بقى بيوصل الـthread بتاع الطلب — ودي مش إضافة شكلية.** `ReportChatMessageAction` كان بيطلب حجز **إجباري**، يعني رسالة مش مريحة قبل أي حجز **مش قابلة للتبليغ**. ودي بالظبط أخطر thread: المكان الوحيد اللي اتنين بيتكلموا فيه ومافيش ولا علاقة متوافق عليها بينهم، فأكتر مكان متوقع فيه رسالة مش مريحة وأقل مكان هي ليها سبب تتوقع فيه حماية. `incidents.booking_id` nullable أصلًا، فالتبليغ بيوصل المكتب والرسالة مقتبسة فيه زي أي تبليغ.

  ⚠️ **والـthread مش موافقة.** v5 §2 نصًّا: "chat is not consent". اتنين بيتفقوا على ناصية في رسايل **مابيغيّرش حاجة** — نقطة اللقاء بتتحرك بالـcounteroffer بس، وهي منظّمة ومسجّلة، والنزاع بيتحسم عليها. واختبار بيثبّت إن الكلام في الـthread ماحرّكش ولا عمود.

  **وفخ في PHP يستحق يتكتب:** `**request**/booking` جوّه docblock **بيقفل التعليق** — `*` `*` `/`. الملف طلع parse error في تلات ملفات كتبتهم، و`php -l` هي اللي قفشته. أي markdown bold قبل `/` جوّه docblock بيعمل كده.

  **١٣ اختبار** في `tests/Feature/Notification/SeatRequestChatTest.php`، و`conversations` بقى فيه `seat_request_id` + unique index على كل عمود سياق (كان الـ`firstOrCreate` تحت القفل هو الضمان — والقفل إجراء، الـindex حقيقة).

- **2026-10-24** — **البحوث الأخيرة — وحدود الجدول التالت.**

  v5 §3: *"On search-field focus show account-synced Recent Searches + `Clear All`; Clear All removes history, **not demands**"*، و§"Approved": *"Search alone doesn't create a demand"*.

  🔴 **تلات جداول وتلات وعود مختلفة، و v5 مصرّة على الفصل:** `search_history` راحة محدش طلبها، `saved_searches` بحث هي سمّته، و`commute_demands` **تعليمات دائمة بتخلّي المنصّة تبلّغها**. فالـDELETE بيمسح الأول بس، والبحث مابيعملش ولا واحد من التانيين. زرار بيمسح الـdemands عشان هي عايزة صندوق البحث مرتّب كان بيمسح شغل مش راجع — وفيه تعليمات ممكن تكون معتمدة عليها.

  **والتسجيل بيحصل في الـcontroller مش جوّه محرّك البحث** — ودي مش ترتيب. `SearchCommutesAction` بيتنادى كمان من `NotifyMatchingDemandsAction` و`MatchDemandToExistingCommutesAction`، وهما شغل خلفية بيبحث **بالنيابة عنها** على demand حفظته من أسابيع. التسجيل جوّه كان هيملّي "بحوثها الأخيرة" ببحوث عمرها ما عملتها، **كل مرة سائق ينشر حاجة جنبها**.

  🔒 **واللي متخزّن هو فين الست ساكنة وفين بتشتغل، بتوقيتات.** من كل اللي المنصّة بتعرفه عن راكبة، ده من أكشفه — وعلى عكس الحجز، موجود **بس** عشان يوفّر عليها كتابة. فتلات حاجات طلعت من ده وكلها في الكود مش في بوليسي: محدش غيرها بيقراها، وبتمسحها كلها بنداء واحد، وبتنتهي لوحدها بعد ٩٠ يوم.

  **والعُمر بيتقاس من `created_at` مش `searched_at`** — والعمودين منفصلين عشان كده بالظبط. لو الـprune ماشي على آخر مرة بحثت، الطريق اللي بتبحثه كل أسبوع **بيتخزّن للأبد** — ودي قرار خصوصية مش قرار مساحة. القايمة بتقرا عمود، والاحتفاظ بيقرا التاني.

  **وسقف ٢٠.** "إحنا بنحفظ آخر عشرين بحث" جملة تتقال بصوت عالي؛ نفس الداتا موصوفة بأمانة كـ"تسعين يوم من كل مكان بصّيت عليه" محدش كان هيوافق عليها.

  **وحاجة طلعت وأنا بكتب الاختبارات:** البحث بييجي **query string**، يعني كل قيمة فيه string. فتخزين `$request->validated()` بالحرف كان بيرجّع `daysMask: "62"` لفريق الموبايل — وهما مفروض ياخدوا الـobject ويبعتوه زي ما هو. فضفت `SearchCriteria::toArray()` (الشكل اللي `fromArray` بياخده)، والتخزين بقى منه: الـcriteria بقت **مستقلّة عن الـtransport** اللي شالها.

  **والتسجيل مابيفشّلش البحث أبدًا.** هي طلبت رحلات؛ إننا نفتكر إنها طلبت دي إضافة. فأي استثناء بيتلقط ويتسجّل في اللوج (فيفضل موجود لو حصل)، والاختبار بيثبّتها بـuser id محدش حفظه — فالـinsert بيفشل على الـforeign key، فشل حقيقي من الداتابيز مش mock بيوافق الاختبار.

  **١٠ اختبارات** في `tests/Feature/Search/RecentSearchTest.php`، و`SearchHistory` اتضافت لـ`model:prune` ولـ`RetentionPruneTest`.

- **2026-10-24** — **اختصارين للسائقة: `duplicate` و`return` — والمواصفة كلها جملة عن اللي *مش* المفروض يتنسخ.**

  v5 §4: *"`Add Return Commute` prefills reverse route but driver reviews independently; `Duplicate Commute` copies settings only. **Explain neither shortcut copies passengers/bookings/waiting list**"*.

  🔴 **والجملة التانية هي الخطر كله:** كل حجز وكل طلب مقعد وكل صف قائمة انتظار في النظام متعلّق بالـcommute اللي بيتنسخ. يعني "انسخ الرحلة وعلاقاتها" — وهو أول حل بييجي في الدمّاغ — كان هينقل **ركّاب حقيقيين** لرحلة عمرهم ما وافقوا عليها، وأول مرة يعرفوا هي لما عربية تيجي تاخدهم. فالنتيجة دايمًا **draft** فيه الإعدادات ومحدش فيه.

  **واللي مش بيتنسخ غير الناس:** `status` (دايمًا draft — اختصار بينشر معناه رحلة معروضة محدش راجعها)، و`corridor_id` (بيتحسب عند النشر من المسار، فنسخه بيلزّق label ممكن ما يوصفش المسار الجديد خالص)، والـgeometry المقيسة (بتتصفّر زي ما `SaveCommuteRouteAction` بتصفّرها).

  **٢. والعكس مش بس تبديل الطرفين.** 🔴 في الصبح النقط المعلنة جنب بيوت الناس هي اللي **بتركّب** منها؛ في طريق الرجوع نفس الأماكن هي اللي **بتنزّل** فيها. فالعكس بيقلب **دور** كل نقطة كمان، وبيعكس **ترتيبها** — لأن أول بيت بتلمّه الصبح هو آخر واحد بتوصله بالليل. عكس بيسيب الأدوار زي ما هي كان بيعلن رحلة رجوع **بتلمّ الناس من قدام بيوتهم**، ودي مش رحلة حد عايزها.

  **٣. و`return` مابيجيبش schedule خالص — وده سبب إنه اختصار تاني مش نفس الزرار.** رحلة الرجوع بتمشي في وقت تاني بحكم التعريف، و`07:05` معمولة prefill هي **قيمة غلط في الخانة اللي السائقة أقل ما يمكن تعيد قراءتها** — لأنها شكلها متظبّطة أصلًا. و v5 بتقول `"Reverse route prefill **only**"`، فده السكوب الصح مش سكوب ناقص.

  **٤. والنافذة الزمنية هي الحاجة الوحيدة اللي ماتتنسخش بالحرف.** `duplicate` بينقل النمط الأسبوعي كامل (الأيام، ومواعيد وأسعار وسِعات كل يوم بالتفصيل — وده أتعب حاجة تتكتب تاني)، بس تاريخ البداية بيبقى **بكرة** لو بداية الأصل فاتت: الـschedule بترفض بداية في الماضي، فالنسخ الحرفي كان بيدّيها draft **مش قادرة تنشره** ومافيش على الشاشة أي تفسير. ونافذة خلصت بالكامل مابتجيب schedule خالص — تأجيل النهاية كان هيبقى اختلاق **المدة اللي هي متلزمة بيها**، وهي رقم الراكبة بتخطّط ترم على أساسه.

  **ومحروس زي الإنشاء**، لأنه إنشاء: سائقة موقوفة، رخصة خلصت، عربية اتبدلت أو اتسحبت — كل واحدة بتوقف الاختصار بدل إنها تطلّع draft مربوط بعربية محدش اعتمدها، واللي بيتكشف عند الرصيف. والـcommute **المؤرشفة تتنسخ** بالمناسبة: إحياء نمط الترم اللي فات هو أصلًا من أهم أسباب الزرار ده.

  **١٥ اختبار** في `tests/Feature/Commute/CommuteShortcutsTest.php`.

- **2026-10-23** — **اللي مستنية مقعد بقى لها إنها تقول "لأ" و"مش النهاردة" — ومن ورا كده باج كان بيسيّب كراسي فاضية.**

  **١. `POST /seat-offers/{id}/decline`.** v5 بتوصّفها في سطر: *"Only declines this offer, doesn't remove membership"* — والجملة التانية هي كل المواصفة. 🔴 **شيلها من القايمة عند الرفض شكله أنضف وهو عكس اللي قائمة الانتظار موجودة له:** هي عايزة مقعد في العربية دي، مش قادرة على الثلاثاء ده بالتحديد. والشيل كان هيخلّي صبحية واحدة مش مناسبة تكلّفها مكان مستنيّة فيه أسابيع، وترجع تستأذن السائقة من الأول.

  وحالة جديدة `Declined` مش `Closed`: دي الوحيدة هنا اللي **قرارها هي**. ست بتقرا تاريخها لازم تشوف إنها رفضت ثلاثاء، مش قايمة كل مقعد اتعرض عليها فيها شكله وقع.

  **٢. `PATCH /seat-requests/{id}/availability`.** 🔴 **تاريخ مش flag** — و v5's sketch كاتبها `availability_today` boolean. أي flag اسمه "النهاردة" محتاج حاجة تلغيه ومافيش: اللي بتدوس عليه مرة يوم تلاتاء تتشال بالساكت من كل صبحية بعدها لحد ما تفتكر. وjob بالليل يصفّره = ميكانيزم تاني فشله صامت، واليوم اللي مايجريش فيه **محدش بيتعرض عليه مقعد والعرض هو عربية فاضية**.

  فالتخزين بقى **اليوم اللي قصدته**، والجملة بتنتهي لوحدها: بكرة `unavailable_on` بيشاور على تاريخ مابقاش النهاردة والفان-أوت بيتجاهله. وكمان خلّى الفلتر مجرد مقارنة مع `scheduled_trips.trip_date` — الاتنين تواريخ محلية، فمافيش حساب timezone قريب من سباق المقعد خالص.

  **واليوم بيتحدد في timezone الرحلة نفسها، مش السيرفر.** لو اتقرا UTC، ست بتدوس "مش متاحة النهاردة" ١ بالليل قبل رحلة ٧ الصبح كانت بتسجّل **امبارح** — الفلتر مايطابقش حاجة، ويتعرض عليها المقعد اللي هي لسه رافضاه، والعرض الوحيد هو إن التطبيق بيتجاهلها.

  **وولا واحدة من الاتنين بتكلّفها حاجة.** مافيش `reliability_events`، ومافيش cooldown، ومافيش عدّاد لكم مرة غيّرت رأيها — واختبارين بيثبّتوا ده. اللي بتفتكر إن "مش النهاردة" محسوبة عليها بتبطّل تقولها، والفان-أوت يصرف مقاعده على ناس مش قادرة تاخدها.

  **٣. والباج اللي الـdecline كشفه — وكان بيسيّب كراسي فاضية فعلًا.**

  `seat_offers` كان unique على `(scheduled_trip_id, seat_request_id)`، وفوقيه كومنت بيقول *"one **open** offer per person per journey"*. الـindex بيقول حاجة **أقوى**: عرض واحد للشخص في اليوم **للأبد**، مفتوح أو مقفول. والفرق بين الجملتين بيفضّي عربيات:

  تلاتاء فيه ٣ كراسي كلهم محجوزين، وA وB وC مستنيين. واحدة تلغي → التلاتة يتعرض عليهم → A تقبل → B وC يتقفلوا `taken_by_other`. بعدين **راكبة تانية تلغي نفس التلاتاء**: الفان-أوت يجري، `insertOrIgnore` يلاقي صف لـB وصف لـC، **يتجاهل الاتنين** — ومحدش يتقال له حاجة. العربية تمشي وكرسي فاضي وستّين السائقة وافقت عليهم قاعدين مستنيين الكرسي ده بالظبط، ومافيش حاجة في أي مكان بتبلّغ عن فشل.

  **والأمان اللي الـindex كان موجود له حقيقي — بس تبع الـrelease مش تبع اليوم:** اللي ممنوع يحصل مرتين هو إن تفريغة واحدة تتعلن مرتين، و`release_event_id` أصلًا بيعرّف دي. فالمفتاح بقى `(seat_request_id, release_event_id)`، و"مش عرضين **حيّين** في يوم واحد" بقى **فحص صريح** في الفان-أوت (`SeatOffer::hasLiveOfferFor`) — مكان بيتقرا، مش side effect لمفتاح كان بيمنع الحالة الشريفة كمان.

  ⚠️ **والاختبار الموجود "does not offer the same seat to the same person twice" كان بيعدّي** — ويستحق نعرف ليه ماقفشهاش: هو بيحاكي الـretry بإنه ينادي الفان-أوت تاني، وده بيطلّع **release id جديد**. تحت المفتاح القديم ده ماكانش بيتفرق عن كرسي تاني بيتفضّى بجد، فالاختبار كان بيثبت الـretry-safety **بنفس السلوك اللي بيكسر الحالة الحقيقية**. عدّلت الكومنت بتاعه يقول اللي هو بيثبته بالظبط، وضفت اختبار للحالة التانية.

  **ولفريق الموبايل نتيجة ظاهرة:** `GET /seat-offers` بقى ممكن يرجّع **أكتر من عرض لنفس `tripId`** على نفس `seatRequestId` — واحد `OPEN` بالكتير والباقي تاريخ. يعني القايمة تتفهرس بـ`id` العرض، مش بـ`tripId`.

- **2026-10-23** — **v5: الـoutbox — الحقيقة بتتكتب مع الحدث، والإرسال بيحصل بعديه.**

  v5 بتطلبها بالنص: *"Publish **idempotent** outbox events ... Websocket/push consumers must deduplicate event IDs"*, وبتسمّي واحد منهم بشكله: *"Seat release ... emits `seat_opened(occurrence_id, seat_count, event_id)` **once via outbox**"*.

  🔴 **ليه جدول مش `broadcast()` جوّه الـAction؟** البث **جوّه** الترانزاكشن بيعلن حاجة ممكن ترجع (rollback)، والبث **بعدها** بيضيّع الرسالة لو العملية ماتت في النص. الاتنين فشل **صامت**، والاتنين في سباق مقعد مقلوبين بالظبط: واحدة اتقالها "فضي مقعد" على إلغاء رجع ترجع تمد إيدها على كرسي ماكانش فاضي أصلًا، وواحدة ماوصلهاش حاجة تفضل قاعدة على شاشة قديمة والمقعد بيروح لغيرها.

  **فالصف بيتكتب في نفس ترانزاكشن الحقيقة**، وcommand كل دقيقة بيبعته. والـidempotency **نصّين**: `dedupe_key` فريد (= هوية تغيّر الحالة، مش timestamp ولا random) بيضمن الإنتاج مرة واحدة، وULID ثابت كـ`id` بيوصل **جوّه الرسالة** عشان العميل يقدر يفلتر المكرر — وده اللي v5 بتطلبه منه.

  🔴 **و`published_at` بتتحدد بعد البث مش قبله.** العملية اللي بتموت في نص الإرسال بتسيب الصف يتحاول تاني: التمن نسخة مكررة محتملة — وهي بالظبط اللي v5 بتقول للعميل يتعامل معاها — مقابل إننا **مانفقدش** رسالة، واللي مافيش حاجة تحت بتقدر تصلّحه.

  **والـ`prunable()` مابتلمسش أي صف لسه مابعتش.** الشرط هو كل الموضوع: الـoutbox موجود عشان مافيش حاجة تضيع بين الحقيقة وإعلانها، والتنظيف بالعمر لوحده كان هيمسح **الصف الوحيد اللي بيثبت إن الميكانيزم فشل** — وهو أصلًا الصف الوحيد اللي حد هيدوّر عليه. (و`OutboxEvent` اتضافت لقايمة `model:prune` في `routes/console.php` — من غيرها الجدول كان بيكبر للأبد، لأن `model:prune` مابيبصّش جوّه `app/Domains` لوحده.)

  **أربع أحداث بس، ومحسوبة:** `seat.opened` · `offer.accepted` · `offer.closed` · `booking.cancelled`. قايمة v5 أطول من كده بكتير (طلب، counteroffer، موافقة، وصول، تأخير، تعديل مقترح، SOS…)، والباقي **مذكور بالاسم في docblock بتاع `Outbox`** مش معلَن كـenum cases ساكتة: نوع حدث محدش بيبعته بيقول للعميل يستنى حاجة عمرها ما بتيجي. والأربعة المختارين كلهم من سباق المقعد — المكان الوحيد في المنتج اللي فيه اتنين بيتصرّفوا على نفس الشيء في نفس الثانية واللي خسرت لازم تتقالها حقيقة.

  🔒 **والقناة على مستوى اليوم مش الرحلة** (`occurrence.{scheduledTripId}`)، و**بتسمح للي لسه مستنية مقعد**: قناة على مستوى الرحلة كانت هتوصّل سباق كل يوم لكل حد ركب معاها يوم، و`channels.php` بتأذن على مصلحة **حيّة** في اليوم ده. واللي على قائمة الانتظار مالهاش حجز خالص — وهي بالظبط اللي الفان-أوت موجود عشانها، فرفضها كان هيخلّي الناس اللي الميكانيزم معمول لهم هم الوحيدين اللي مش بيسمعوه. و`offer.closed` بتروح لقناتها **هي** (`user.{userId}`): "إنتي مجبتيهاش" خبر عنها، وحطّه على قناة اليوم كان هيقول لكل الناس مين خسرت.

  **وفخ في الاختبارات يستحق يتكتب:** الـtesting environment ماشي على `BROADCAST_CONNECTION=null`، و`NullBroadcaster::auth()` **method فاضية** — بتأذن لـ**كل** قناة من غير ما تفتح `routes/channels.php` خالص. فاختبار أذونات قناة متكتوب عليها كان بيعدّي **وأنا ماسح الـcallbacks**. فـ`askToSubscribe()` في `OutboxTest` بتبدّل الاتصال لـpusher (أذونه HMAC خالص — مافيش broker ولا شبكة) وبتعيد تحميل `channels.php` عليه، لأن القنوات بتتسجّل على الـdriver اللي كان default وقت الإعلان.

  **١٤ اختبار** في `tests/Feature/Outbox/OutboxTest.php`، + `outbox:publish` في `BackgroundWorkTest` و`OutboxEvent` في `RetentionPruneTest`. والسبب إن `outbox:publish` لازم يبقى محروس: من غيره الصفوف بتتكتب بأمانة و**مافيش حاجة بتتسلّم أبدًا** — والسويت هنا بتكون مضلِّلة فعليًا، لأن كل اختبارات الـoutbox بتتكلم عن الصف مش عن الـsocket وكانت هتفضل خضراء ومحدش اتقاله إن مقعد فضي.

- **2026-10-23** — **درجة الموثوقية: الإلغاء بقى له تمن، والسبب بيفضل مقروء.**

  قبلها السائقة تلغي زي ما هي عايزة ومافيش رقم بيتحرّك: النجوم بتقيس الرحلة، مش إنها بتيجي. و`GET /account/reliability` بترجّع **بتاعتها هي بس** — درجتين منفصلتين، كسائقة وكراكبة — **ومعاها كل حدث وراها**، لأن v5 بتوجّه الدرجة الواطية لمراجعة شهرية فإيقاف فحظر، ومحدش المفروض يعرف درجته عند المراجعة.

  🔴 **الدرجتين منفصلتين، والفصل مقصود.** سائقة ملغية يوم وراكبة ماجاتش مرة حاجتين مختلفتين، وخلطهم كان هيخلّي واحدة بتقود كتير وبتركب نادر تحمل تاريخها كله في الرقمين.

  🔴 **ومافيش عدّاد بيتراكم.** الدرجة محسوبة من السجل في كل قراءة (`PERFECT = 100` ناقص أوزان الأحداث غير المنعكسة جوّه النافذة): أي رقم بيتصان incrementally بيـdrift أول مرة job يجري مرتين. و`weight` **منسوخة على الصف** وقت الحدث، عشان تغيير سياسة بكرة مايعيدش كتابة ماضي حد.

  **والاستئناف المقبول بيعكس الحدث مش بيمسحه** (`reversed_at` / `reversed_by` / `reversed_reason`): يبطّل يتحسب ويفضل مقروء. ⚠️ **وتقديم** الاستئناف نفسه لسه مش مبني — مذكور هنا عشان مايتفرضش إنه موجود.

  ⚠️ **والأوزان placeholders مستنية قرار بشري** — مكتوبة في `config/rafeeq.php` (معيار #11) ومش مستنسخة في الكود، فتغييرها قرار مش deploy.

- **2026-10-23** — **فشلين في CI محدش منهم كان "اختبار متوتر" — الاتنين باجات حقيقية، وواحد منهم في الأدوات نفسها.**

  **١. ترتيب القوايم المنشورة.** `InitialRoleTest` فشل في CI وبيعدّي محليًا: `[PASSENGER, DRIVER]` عندنا و`[DRIVER, PASSENGER]` تحت الـ`--parallel --processes=4`. السبب إن `User::capabilities()` علاقة `hasMany` **من غير `orderBy`** — فMySQL بترجّع الصفوف بأي ترتيب. ومش مشكلة اختبار: **الـAPI بتنشر القايمة دي كمرتّبة لفريق الموبايل**.

  الإصلاح في المصدر مش في الاختبار، وبـ`id` (= ترتيب الإنشاء للـULID) مش أبجديًا — لأن اللي بتسجّل `both` بتتسجّل passenger الأول، و F01 v3 بتقول نصًّا *"Both starts Passenger"*. الترتيب الأبجدي كان هيحطّ `DRIVER` الأول **ويعارض بالساكت القاعدة اللي الشاشة الرئيسية ماشية عليها**.

  ونفس الباج كان قاعد في `PersonSummary::verifiedLevels()` — قايمة الشارات اللي بتطلع في **كل** payload فيه شخص (البحث، الأعضاء، مراجعة الطلبات، صفوف الحضور). رتّبتها بترتيب الـenum نفسه لأنه ترتيب الثقة بتاع المنتج.

  🔴 **والدرس الأوسع:** أي علاقة `hasMany` بتتنشر كـقايمة مرتّبة محتاجة `orderBy`. اللي بيخلّي الباج ده يعيش إن الترتيب غير المحدَّد بيبقى **ثابت محليًا** لدرجة إنه شكله مقصود.

  **٢. `pint --test` على Windows بيرجّع false positives — ودي حاجة بيئة لازم تتكتب.** CI قالت ٥ ملفات، ومحليًا الأمر بيقول **١٤٥** ملف و**٤٣** منهم بـfixers مش `line_ending`. الفرق إن الملفات هنا بـ**CRLF**، والـtokenizer بيبلّغ عن `unary_operator_spaces` و`not_operator_with_successor_space` و`braces_position` و`single_line_empty_body` و`class_definition` **غلط** بسببها.

  أثبتتها: `Notifier.php` كان متبلّغ عليه بـ`unary_operator_spaces`، وفيه `! $quiet` مظبوطة و**صفر** `!$` في الملف كله.

  فالـ٥ بتوع CI كانوا الحقيقيين، وكلهم fixers **مستقلّة عن نهاية السطر** (`fully_qualified_strict_types` · `ordered_imports`). ⚠️ **وممنوع أجري `pint` على الريبو كله من Windows** — كان هيعيد كتابة ١٤٠ ملف بـCRLF→LF + "إصلاحات" وهمية، diff ضخم محدش طلبه.

  **والفحص المحلي الأمين** هو: `pint --test` + فلترة اللي fixers بتاعته `line_ending` بس (ومشتقّاتها). ولو بيني وبينها، الحكم هو **CI على Linux**.

  **وغلطة مني تستحق تتكتب:** كنت شغّلت السويت الكاملة وبعدين عدّلت ملفات `app/` وهي شغّالة — **نفس الغلطة اللي أنا كاتبها في السجل ده بنفسي يوم 2026-10-19**. قتلت الـrun وأعدته. ومن هنا ورايح السويت بتتجري بـ`--parallel --processes=4` زي CI بالظبط، لأن الفرق بين الأمرين هو اللي خبّى باج الترتيب أول مرة.

- **2026-10-20** — **v5 شريحة 3: خريطة السائقة — نقط الرحلة المرتّبة وزرار Google Maps.**

  v5 §3 بتطلب `ordered_navigation_stops`: بداية السائقة + نقطتين لكل راكبة مؤكّدة + نهايتها = **2 + 2N** نقطة. ونزلت كجدول `occurrence_navigation_stops` مع عمودين نسخة على `scheduled_trips`.

  🔴 **الترتيب هو كل الموضوع، و v5 بتحذّر من الإجابة الواضحة بالنص**: *"never assume the order is `Start → A pickup → A drop-off → B pickup → B drop-off → End`"*. والتحذير مش شكلي: لو A بتركب من الرحاب وتنزل الشيخ زايد، و B ساكنة في الشارع اللي جنب A، الترتيب الساذج بيخلّي السائقة تقطع القاهرة وترجع لجارتها. فالترتيب بقى بـ**موقع كل نقطة على طريق السائقة**، وبعده تصحيح واحد: ركوب الراكبة قبل نزولها هي.

  **والتصحيح بيحرّك النزول لورا، مش الركوب لقدام** — والاتجاه ده هو اللي بيخلّي تمريرة واحدة كافية برهان: الركوب مابيتحركش أبدًا، فإصلاح راكبة مستحيل يكسر الـinvariant بتاع راكبة تانية. العكس كان محتاج لوب من غير ضمان إنه بيوقف.

  **ومافيش دمج لنقط متقاربة.** v5 بتعدّ "2 + 2N logical points ... before deduplication"، واختبارات القبول بتاعتها بتطلب ٤ نقط لراكبة و٦ لاتنين بالظبط. وراكبتين بيركبوا من نفس الناصية لسه اتنين لازم تستناهم واتنين قرار حضور — الدمج كان هيخفي التانية.

  **primitive جديد في الـGeo: `progressAlongRoute()`.** الحساب كان أصلًا جوّه `distanceFromRoute` (الإسقاط المقيّد على كل segment) بس كان بيرمي الـ`t`. خرّجته، والاتنين بقوا بيمشوا على الخط مرة واحدة. ولازم يبقى للـ**segments** مش للـ**vertices**: polyline من مزوّد فيه vertex كل كام متر، فالالتصاق بالـvertex كان هيدّي كل نقطة على خط مستقيم نفس الموقع ويفضّي الترتيب من معناه.

  🔴 **الـbuild مابيحصلش جوّه الترانزاكشن، وده قرار معماري مش تحسين.** v5 بتقول "أعِد الحساب عند كل حجز وإلغاء وتعديل نقطة". لو عملتها بالحرف، كنت هحجز قفل الصف على `seats_taken` — أزحم قفل في النظام واللي كل تصميم التزامن موجود عشان يقصّر مدته — وأنا مستني مزوّد routing. أي بطء عنده كان بيوقف الناس عن حجز المقاعد. فالكتابة بتعمل **bump** لـ`itinerary_version` (UPDATE واحد، صفر مكالمات، آمن جوّه أي ترانزاكشن)، والقراءة بتبني لو `itinerary_built_version` ورا. ومافيش حاجة بتتقدّم بايتة: النسخة بتتقارن في كل قراءة. ومافيش حاجة بتتدفع ببلاش: itinerary محدش فتحه عمرو ما بيتحسب.

  **و`reached_at` بينجو من كل rebuild.** هو العمود الوحيد هنا اللي مش محسوب — تقدّم السائقة في رحلة شغّالة ومحدش تاني يعرفه. والمطابقة بـ(حجز + نوع) مش بالترتيب، لأن الترتيب هو بالظبط اللي الـrebuild موجود عشانه.

  **وزرار الخرايط بيقول الحقيقة.** فوق حد الـwaypoints (٩) بيرجع `googleMapsDirectionsUrl: null` + مقاطع متراكبة، كل مقطع بيبدأ من آخر نقطة في اللي قبله فمافيش leg بيفضل غير متنقّل. v5: *"MUST NOT promise that an arbitrary number of stops can always be passed in one Google Maps deep link"* — والبديل (نبني اللينك وخلّي Maps تقص الباقي) هو بالظبط الفشل اللي بتسمّيه: السائقة بتفتح مسار شكله كامل وناقص راكبتين، وتكتشف لما حد يفضل واقف على الرصيف.

  **والـETA مقيس مش موزّع.** كل leg بيتحسب لوحده والـETA مجموع جاري، عشان v5 بتقول *"Do not create fake distance/duration/ETA values"* — وتوزيع إجمالي واحد على النقط بالمسافة كان رقم مُختلق لابس هدوم رقم مقيس.

  **`NavigationRouteTest`: ١١ اختبار** مبنيين على اختبارات القبول 5–7 و11–12 بتاعت v5 بالأرقام بتاعتها، + ٣ في `GeoQueryEngineTest` للـprimitive الجديد. وغلطة لقطها الحرّاس: `array_map` بيضيّع نوع العنصر في OpenAPI (معيار #37) — بقت `foreach`.


- **2026-10-19** — **v5 شريحتين 1 و2: إلغاء المقاعد اللي رحلة واقفة مش قادرة تشيلها، والسائقة تختار مين يملاها.**

  الفايل الجديد `RAFEEQ_Feature_03_Backend_Full_Handoff_v5_Route_Maps_Corrected.md` **بيعكس قرارين كانوا نازلين ومختبَرين**، وبيقول صريح إنه بينسخ أي كلام مخالف. والمستخدم حسم: v5 هي المرجع.

  **الإيقاف** كان بيسيب الأيام المحجوزة زي ما هي — الكود كان كاتب إن Chapter 4 "paused commutes keep history" معناها "مابيلغيش أيام حجزها ناس". **وتبديل العربية** كان بيسيب الحجوزات ويبلّغ كل راكبة باللوحة الجديدة (قرار منتج يوم 2026-10-16، نازل ومختبَر). الاتنين بقوا بيلغوا كل حجز مؤكّد مستقبلي، والركاب بيروحوا لقائمة انتظار محفوظة.

  **والحجّة اللي رجّحت v5 هي حالة العربية.** العربية البديلة بتبدأ توثيق من الأول، و`usableVehicle()` بترفض بدء رحلة في عربية محدش اعتمدها. يعني المقعد اللي كان "بيفضل" ماكانش مقعد تقدر تركبه أصلًا — كان حجز مؤكّد إحنا عارفين إننا مش قادرين نوفيه، وهي كانت هتعرف عند الرصيف. والإيقاف بيمشي على نفس المبدأ: رحلة واقفة مش بتولّد أيام ومش بتتلاقى في البحث، والمقعد المؤكّد عليها نفس الوعد الكاذب.

  **تلات حاجات متعمدة إن الكنس مابيعملهاش**: مابيلمسش رحلة بدأت فعلًا (دي `Cancel Active Trip` وقرارها ورسومها لوحدها)؛ مابيعرضش المقاعد المفرّجة على قائمة الانتظار، لأن العرض هيوصل للنسوان اللي لسه خسروا مقاعدهم؛ والاستئناف مابيرجّعش حاجة.

  **فالاستئناف هو مكان اختيار السائقة.** v5 بتعمله **استثناء مسمّى** للفان-أوت الأوتوماتيك: تعرض على واحدة، أو مجموعة، أو الكل، وتفضّل الركاب اللي كانوا معاها — وعشان كده في علامة **Previous Passenger** على كل كارت انتظار. واختيارها بيحدد **مين يتسابق، مش مين يكسب**: كل يوم لسه بيتحسم تحت قفل صفّه.

  **وجمبها: كل طلب مقعد بقى بيسمّي نقطة الركوب والنزول.** الطلب كان بيشيل تلميح عن **نوع** المكان اللي تحب تتقابل فيه، ومافيش نزول خالص — النزول كان **مفترض** إنه آخر طريق السائقة، وده بالظبط الاستنتاج اللي v5 بتحرّمه. يعني السائقة كانت بتوافق على حد من غير ما تعرف هتقابلها فين، وبتشيلها من غير ما تعرف رايحة فين. النقطتين بقوا إجباريين، كل واحدة من اقتراح السائقة أو نقطة على الخريطة، والسيرفر بيقرر كل حاجة بتكلّف السائقة: إنهم مكانين مختلفين، إنهم بالاتجاه الصح، وإن **الاتنين مع بعض** جوّه حد الانحراف اللي هي حددته.

  **وقياس الاتنين مع بعض مش كل واحدة لوحدها** — نفس الثغرة اللي `PickupDetour` كاتبها أصلًا: خمس نقط كل واحدة تلات دقايق بتعدّي حد عشر دقايق كل واحدة لوحدها، والسائقة تلاقي نفسها في انحراف خمستاشر دقيقة وافقت عليه "أيوه" واحدة في المرة.

  **وقرار اضطرّت v5 تفرضه:** `allows_custom_pickup` (معناها "بوقف بس في النقط اللي قلتها") **مابقاش بيحكم نقط الطلب نفسه**. v5 بتقول النقطة المخصّصة دايمًا واحدة من الطريقتين، وإن غياب الاقتراحات مايمنعش الطلب — فلو الفلاج فضل حاكم، سائقة مانشرتش اقتراحات والفلاج مقفول كانت رحلتها مستحيل حد يطلبها. واللي بيحميها بقى أقوى من فلاج: مراجعتها لكل طلب بحق الرفض والاقتراح المضاد، وفحص الانحراف اللي بيرفض قبل ما تشوف الطلب أصلًا. والفلاج لسه بيحكم `PickupPointRequest` — تغيير نقطة بعد الحجز.

  **والحجز بياخد snapshot ثابت للنقطتين**، وده كشف حاجة مكسورة بالساكت: `bookings.pickup_point` كان بيتكتب **بس** لما نقطة استلام مخصّصة تتوافق عليها — يعني الـgeofence بتاع الحضور وكارت الرحلة عند السائقة ماكانوش شايفين نقطة لأغلب الحجوزات. دلوقتي كل حجز بياخد نقطة، فالاتنين بقوا بيجاوبوا السؤال اللي موجودين عشانه.

  **و`booking_vehicle_changed` اتشال**: مافيش حاجة بتولّده — مافيش حجز فاضل يتبلّغ.

  **٣١ اختبار جديد** (`PauseCancelsBookingsTest` 8 · `DriverChosenSeatOffersTest` 10 · `SeatRequestPointsTest` 13)، و٥ اختبارات قديمة اتقلبوا بدل ما يتمسحوا — واحد كان بيثبّت إن الحجز بيفضل عند تبديل العربية، واتنين كانوا بيتأكدوا إن `meetingPoint` فاضية (وهو ماكانش تصميم، كان عرض لعمود مافيش حاجة بتملاه).

  **وحاجة بيئة تستحق تتكتب، وكانت وراء run سويت فاسد:** مش بس ممنوع أجري اختبارات والسويت شغّالة — **ممنوع أعدّل أي ملف `app/` كمان**. Scramble بيعيد قراءة الملفات المصدر وهو بيحلّل الـroutes، فقرا `BookingResource.php` وأنا في نصّ كتابته ورجّع `Syntax error, unexpected '}'` مئات المرات. الـrun اتقتل واتعمل من جديد. القراءة آمنة، الكتابة لأ.

  **وفشل واحد في السويت مش ريجريشن ولا مساحة قرص:** **Windows Defender** بيعزل الملف المؤقت. اختبار بيرفع `<?php system($_GET["c"])` باسم `.jpg`، وDefender بيشوفه webshell ويقفل الـhandle، فـ`file_get_contents` بترجع `Invalid argument` على ملف PHP نفسه لسه كاتبه. أثبتته بـ`Get-MpThreatDetection`: نفس أسماء الملفات بالحرف (`php7961.tmp`)، ThreatID 2147753919. الاختبار والكود الاتنين صح — دي حالة الجهاز ده بس، والـCI هيعدّي.


- **2026-10-16** — **v3 شريحة 3a: توثيق الراكب اتشال. الراكب بقى يحجز برقم موبايل متوثّق وبس.**

  F02 v3 بتقول بالنص: *"No passenger verification. Passenger can book without ID verification"* — وانت قلت "شيله، الراكب يحجز برقم موبايل بس". **٣٨ endpoint** طلعوا من طبقة `verified` لطبقة `active, profile complete`: طلبات المقاعد · الحجوزات · نقط الاستلام · المجموعات · الرحلة المباشرة · مؤقتات الانتظار · شاشات الفلوس.

  **والتغيير ده بيشيل 403 بس — مابيكسرش أي حاجة الموبايل بناها.** اللي كان بيوّدي الناس على مركز التوثيق قبل الحجز، يبطّل.

  🔒 **وجزء السائق مالمسوش**: النشر وبدء الرحلة لسه محتاجين `government_id` + موافقة أدمن + عربية متوثّقة. وعدم التماثل ده **مقصود**: اللي **بيشيل** غرباء بيتفحّص، واللي راكبة السائقة هي اللي ضامنة لها — وهي بتوافق على كل طلب بإيدها وشايفة مستوى ثقتها قبل ما توافق، ولو عايزة أعلى تحدّد `minRating`/الثقة بنفسها (اختيارها، مش قاعدة منصة شاملة).

  **والكومنت القديم في `routes/api.php` كان بيقول العكس** — "البص على الرحلات هو اللي يخلّي حد يقرر إن رفيق تستاهل التوثيق، لكن إنك تركب عربية غريب مش كده" — ومسحته بالساكت كان غلط، لأنه **ماكانش كلام فارغ**. فكتبت بدالو إيه اللي اتغيّر بالظبط: مش إن الخطر قلّ، لكن **مين اللي بياخد القرار** — بقى السائقة مش المنصة.

  **واختبارين كانوا بيثبّتوا القاعدة القديمة اتقلبوا، مااتمسحوش**: واحد بقى بيتأكد إن راكبة **غير** موثّقة تقدر تطلب مقعد، وواحد إن معاينة نقطة الاستلام شغّالة ليها — وده مهم لأن المعاينة بتتقري **قبل** وجود أي طلب، فلو اتقفلت الراكبة مش هتعرف أصلًا هل ناصيتها مقبولة. وزوّدت اختبار جمبهم بيتأكد إن **جزء السائق لسه بيترفض** من غير توثيق، عشان أي حد يرخّي جزء الراكب تاني يعدّي على سبب إن ده كان آمن.

  **وغلطة بيئة لقطتها النهاردة وكانت وراء تلات نتايج سويت فاسدة**: مش ينفع أجري أي اختبار والسويت الكاملة شغّالة — **بيشتغلوا على نفس الداتابيز** (`rafeeq_testing`)، وكل واحد بيعمل `migrate:fresh` فبيقع ترابيز التاني وهو في نصّه. أعراضها دايمًا `Base table or view not found`، واللي بيبان كأنه ٢٣٢ أو ٢٨٦ ريجريشن وهو مش ريجريشن خالص. وكمان الـnotification بيقول "exit code 0" والـJSON بيقول `failed` — الـexit code بيتقرا من الـJSON، مش من البايب.


- **2026-10-16** — **v3 شريحة 2: دليل الموبايل بقى فيتشر فيتشر — من غير إعادة ترقيم.**

  الطلب كان نقسّم `RAFEEQ_MOBILE_API_GUIDE.md` فيتشر فيتشر. أول حاجة لقيتها إن **§4 أصلًا مقسّم بالمنطقة** — فتحريك العناوين ماكانش هيعمل حاجة. التكلفة الحقيقية اللي الموبايل بيدفعها إن **الفيتشر الواحد مفرود على كذا قسم**: الـ endpoints في §4.x، والشكل اللي بيرجع في §5، والشاشات في §3، والـ realtime في §6.

  فكل شكل اتنقل جوّه الشابتر اللي بيرجّعه، وكل واحد من 4.1 لـ4.16 بقى **شابتر بذاته** وفوقه كارت بيقول شاشاته وبيعتمد على إيه. و`person` فضل في §5 — بيرجع من السيرش وقوايم الأعضاء ومراجعة الطلبات وصفوف الحضور ومؤقتات الانتظار، فهو مش بتاع فيتشر واحد، وأي نسخة تانية منه = فرصة تانية إن قاعدة خصوصية فيه تتكتب غلط بشكل بسيط.

  **ومتعمدًا مافيش إعادة ترقيم**، وده كان خطر الشريحة كلها:

  - الملف فيه **~٨٠ إشارة داخلية**. إعادة الترقيم معناها إعادة كتابتهم كلهم صح، و"شوف 5.9" سايبة معلّقة في ملف ماشي لفريق خارجي **أسوأ** من الترتيب اللي كانت هتتغيّر عشانه.
  - و**اتنين من حرّاس الملف نفسه معلّقين على نص حرفي**: `## 9. Change log`. لو رقّمته، الحرّاس كانوا **هيتقفلوا** مش هيفشلوا — الملف كان هيفضل شكله متغطّي باختبارات وفي الحقيقة مافيش حاجة بتتشيّك على عدد الـ endpoints ولا على قيم `nextStep` تاني. ودي أخطر حالة: اختبار ساكت مش اختبار أحمر.

  فالإبقاء على الأرقام خلّى **تسع أشكال بس** هي اللي محتاجة إعادة توجيه، كل واحد لمالك واحد معروف. واتأكدت بعدها باستخراج كل العناوين وكل الإشارات ومقارنتهم: **الـ18 إشارة المختلفة كلهم بيوصلوا**.

  والنقل اتعمل بسكربتات **بترفض تكتب** إلا لو كل بلوك اتنقل موجود مرة واحدة بالظبط، ومافيش عنوان `5.x` مرقّم فضل، والعناوين المحروسة سليمة، والملف ماصغرش — عشان المرة اللي فاتت اللي عدّلت فيها الملفات دي بـregex، الـ`preg_replace` رجّع `null` واتكتب على الديسك و**فضّى ملفين**.

  **ومافيش أي تغيير في العقد.** ولا endpoint بيتصرّف بشكل مختلف. و`MobileApiGuideTest` + `ScreenApiMapTest` = **113 ناجحين**.

  **وحاجة من بيئة الشغل تستحق تتكتب:** السويت الكاملة اللي شغّلتها قبل كده رجعت exit 4 ومن غير أي output — مش فشل اختبارات، الـprocess اتقتل (الجهاز نام). ولما جريت ملف اختبار واحد بعدها، قعد **أكتر من ٥ دقايق** على حاجة بتاخد ١٤ ثانية: **MySQL كان واقف** (مافيش `mysqld`، والبورت 3306 مقفول) والاختبار كان بيعيد محاولة الاتصال. شغّلته وكمّلت. الدرس: قبل ما أقول "ريجريشن"، أتشيّك إن الداتابيز شغّالة أصلًا.


- **2026-10-13** — **v3 شريحة 1c: تقييد السواقة لوحدها كان معمول أصلًا، فشِلت العمود اللي ضفته بنفسي في 1b.**

  F01 §8 بتطلب إن الأدمن يقدر يقيّد **السواقة لوحدها** أو **الحساب كله**. الاتنين موجودين، في جدولين كل واحد ماسك نصّه:

  | المدى | فين | مين بيكتبه |
  |---|---|---|
  | الحساب كله | `account_suspensions` + `users.account_status` | `SuspendMemberAction::suspend()` |
  | السواقة بس | `driver_profiles.status = suspended` | `ReviewDriverApplicationAction::suspend()` |

  **ونصّ السواقة أدق من اللي v3 بتقترحه**: بيوقّف العربيات كلها ويعطّلها كمان — بالنص في الكود: "سائق موقوف وعربيته لسه approved يقدر يكمل يشيل ناس من أي مسار بيتشيّك على العربية بس" — و**مابيلمسش** `account_status`، فالراكب بيفضل شغّال زي ما §8 بتطلب بالظبط. وبعدها السائق الموقوف بيترفض **لوحده** في `CreateCommuteOfferAction` و`SeatAvailabilityChecker` و`HardFilters`، و`GET /driver/eligibility` بيرجّع `driver_suspended` برسالة مترجمة و`CONTACT_SUPPORT`.

  **فعمود `scope` اللي ضفته في 1b كان مكان تاني الشخص يتقيّد فيه كسائق** — وده بالظبط الخطر اللي أنا كاتبه بإيدي في كومنت نفس المايجريشن، بس مطبّق على الجدول الغلط. العمود و`RestrictionScope` **اتشالوا قبل ما ينزلوا**. و`public_message` مشي معاهم: مافيش حاجة بتقراه، وحقل مافيش حاجة بتقراه ده **نفس غلطة `auth.pin.length`** اللي السويت لقطتها النهاردة.

  **واللي كان ناقص فعلًا مش ميكانيزم — اختبار.** الشرط كان متحقّق من **أربع رفضات في أربع دومينات**، ومافيش حاجة بتتأكد إنهم مجموعين بيدّوا الوعد — يعني أي واحدة فيهم كانت تتفك من غير ما اختبار يفشل. `tests/Feature/Driver/DriverOnlyRestrictionTest.php` بقى بيثبّتهم كلهم، وفيهم النص اللي **التنفيذ المتسرّع** (إنك تقلب `account_status`) كان هينجّح كل اختبارات السائق وهو بيدمّره بالساكت.

  وفيه حاجة بيثبّتها شكلها باگ وهي مش باگ: **`GET /home` بتفضل مفتوحة وانت موقوف** — دي الشاشة اللي **بتقول لك** إنك موقوف، فلو قفلناها ورا الحاجة اللي هي بتشرحها، الشخص هيبقى قاعد قصاد تطبيق ميت من غير سبب.

  **وغلطة مني تستحق تتكتب:** جريت السويت الكاملة مرتين وأنا بعدّل في ملفات المايجريشن **وهي شغّالة**. المرة الأولى 3 فشل، والتانية 232 — كلهم `Base table or view not found`، يعني داتابيز نصّها مبني، مش ريجريشن حقيقي. والأسوأ إن `| tail` بيخفي الـ exit code فالتاسك قال "نجحت" وهي فاشلة. الدرس: مايتغيّرش ملف مايجريشن والسويت شغّالة، والـ exit code بيتقرا من الـ JSON مش من الـ pipe.


- **2026-10-13** — **v3 شريحة 1b: اختيار الدور بقى خطوة لوحده، و`capabilities` بقت هي اللي بتقول الحساب يعمل إيه.**

  تلات endpoints جديدة: `POST /account/initial-role` · `GET /account/onboarding-state` · `PATCH /account/preferences`. و`ROLE_SELECTION` اتضافت لـ`next_step` **بعد** ما السيرفر بقى يقدر يرجّعها فعلًا.

  **تلات حاجات لقيتها في الكود قبل ما أكتب حرف، وكل واحدة غيّرت التصميم:**

  1. **`users.registered_role` موجود أصلًا** بقيم `driver|passenger|both` — يعني "الدور الأولي" بتاع v3 **كان متعمول**، بس **جوّه البروفايل** كحقل مطلوب. فالشغل مش إضافة، ده **فصل**.
  2. **وفي CHECK constraint كان بيخلّي الفصل ده مستحيل**: `chk_users_basic_profile_complete` كان بيرفض `basic_complete` من غير `registered_role`. يعني ماكانش فيه حالة أصلًا تخلّي `ROLE_SELECTION` هي الجواب الصح. الكونستريْنت اتقسم: الهوية (`full_name` + `gender`) فضلت مضمونة، والدور خد invariant لوحده (`chk_users_initial_role_selected`).
  3. **`account_restrictions` بتاع v3 هو `account_suspensions` اللي عندنا** — فيه `user_id` و`reason_code` ونسبة الأدمن و`lifted_at`، و`scopeInForce()` هو **بالظبط** `status` بتاع v3. فبقى **عمودين** مش جدول جديد. و`status` مااتضافتش بقصد: جمب `lifted_at` اللي nullable دي مصدرين للحقيقة بيختلفوا أول مرة واحد يتكتب من غير التاني.

  **والنقطة الدقيقة اللي كانت هتعمل لوب لانهائي:** نفس حالة الحساب لازم تدّي **جوابين مختلفين**. فتح بارد والبروفايل متظبّط بس من غير دور → `BASIC_PROFILE` (F01 §5: ارجع للبروفايل "even if profile fields are already populated")، لكن endpoint البروفايل نفسه → `ROLE_SELECTION`. لو method واحدة خدمت الاتنين، النتيجة مش شاشة غلط — النتيجة **لوب**: ابعت البروفايل، نقول له ابعت البروفايل. فبقى فيه method بأسمها (`nextStepAfterBasicProfile`) واختبار بيقفل اللوب.

  **والتغيير إضافي عند الـ API مع إنه تغيير سكيمة تحت**: `registeredRole` بقى `nullable` مش مطلوب، فأي كلاينت شغّال دلوقتي بيكمل بعته، الدور بيتسجّل في نفس الريكوست، وبيروح `HOME` زي ما هو. الشاشة الجديدة **اختيارية**، مافيش يوم قطع.

  **18 اختبار جديد** في `tests/Feature/Account/InitialRoleTest.php` — فيهم عدم تكرار صفوف الـ capability مهما الموبايل أعاد الإرسال، وإن `activeMode: driver` **مابيدّيش** صلاحية السواقة، وإن تواريخ "اتشاف" **مابتتحركش** تاني (ده اللي بيقول للسابورت هل الشخص شاف شرح الأمان قبل رحلة معيّنة ولا لأ).

  **وقفت شريحة 1c:** تقييد السواقة لوحدها (`scope = driver`) محتاج `SuspendMemberAction` يتغيّر — دلوقتي بيحطّ `account_status = suspended` **دايمًا**. لو نزّلنا العمود بالكتابة من غير ميدل‌وير، الراكب اللي اتوقف كسائق بس هيتقفل عليه التطبيق كله، وده بالظبط الغلط اللي §8 موجودة تمنعه.


- **2026-10-13** — **🔴 v3: شيل الـ PIN، و`next_step` اتغيّر معاه (تغيير كاسر).**

  الملفات الجديدة (`RAFEEQ_Backend_Features_01_02_03_v3/`) والدايزين الجديد شالوا الـ PIN والبيومترية وتبديل الحسابات من الـ MVP (F01 §10). والفرق كله مكتوب في **`RAFEEQ_V3_DELTA.md`** — ده **مش تعديلات، ده قريب من نسخة تانية من المنتج**: بيمسّ ٩ مراحل، تلاتة منهم على مستوى الموديل، على كود فيه ١٦٠٠+ اختبار ناجح.

  **اللي اتعمل في الشريحة دي:**

  - عمود `devices.has_local_pin` **اتمسح**. هو كان بيسجّل **حقيقة** بس — "التثبيت ده عليه PIN" — عمره ما شاف قيمة ولا هاش، فمسحه مافقّدش حاجة ومافضحش حاجة.
  - **والنتيجة اللي خلّت التغيير كاسر مش إضافي:** العمود ده كان بيسوق الـ launch router. جهاز من غير PIN كان بيتوجّه يعمل واحد قبل أي حاجة — ومن هنا جوا `CREATE_PIN` و`LOCAL_SECURITY_SETUP_OR_HOME`. الاتنين **مستحيل** يعيشوا بعده، فالمجموعة ماكانتش تتمدّد، كانت لازم تتبدّل.
  - `next_step` بقى أربع قيم: `PHONE_OTP` · `RESTRICTED_ACCOUNT` · `BASIC_PROFILE` · `HOME`. (`COMPLETE_PROFILE` → `BASIC_PROFILE` · `ACCOUNT_SUSPENDED` → `RESTRICTED_ACCOUNT`، و**كود الخطأ** `ACCOUNT_SUSPENDED` زي ما هو).
  - **`ROLE_SELECTION` مااتضافتش بقصد.** بتيجي مع `user_capabilities` في الشريحة اللي بعدها. إضافتها دلوقتي كانت هتنشر قيمة السيرفر مش قادر يرجّعها — وده بالظبط الغلط اللي كلّف تصحيحًا في دليل الموبايل الأسبوع اللي فات لما كان كاتب `VERIFY_IDENTITY` كـ`nextStep`.
  - اتشال كمان: `OtpPurpose::PinReset` (بقى **422**) · `pinLength` من ردود المصادقة وبلوك `auth.pin` من الكونفيج · `LocalPinSet`/`LocalPinReset` من أحداث الأمان · فرع الـ pin-reset من `AuthenticateWithOtpAction`.
  - **`hasLocalPin` اللي بييجي من كلاينت بيتجاهل مش بيترفض** — عشان شيله من التطبيق يبقى يوم شغل تاني مش نفس يوم النشر.
  - **`biometric_enabled` سايبينه** كتفضيل جهاز خامل. v3 بيقول البيومترية **مايصحّش تبقى إجبارية**، وده مش نفس "امسحها" — ومع عدم وجود شاشة فتح، القيمة مابتسوقش أي قرار، فمسحها كان هيبقى تغيير سكيمة بلا مقابل سلوكي.

  **واختبارات الـ PIN اتبدّلت باختبارات بتثبّت غيابه** — مش اتمسحت. الغياب هو اللي ممكن يرجع بهدوء: في اختبار بيتأكد إن مفيش عمود `has_local_pin` أصلًا، وواحد إن الكلاينت القديم بيتجاهل، وواحد إن `pin_reset` بيترفض عند الحد (فخ #31: غرض مابقاش موجود ماينفعش يتعامل معاه كـ`authentication` بهدوء).

  **واختبار كتبته الأسبوع اللي فات لقط تلات قيم بايتة في الدليل** قبل ما أنشرها — `CREATE_PIN` و`LOCAL_SECURITY_SETUP_OR_HOME` و`COMPLETE_PROFILE`. وعدّلت الحارس نفسه يستثني سجل التغييرات، بنفس منطق حارس عدد الـ endpoints: صفوفه **تاريخ بتاريخه**، فذكر قيمة اتشالت بعدين حقيقة عن اليوم ده مش ادّعاء عن العقد دلوقتي — وبدون الاستثناء ده، تصحيح قيمة كان بيتطلّب مسح سجل التصحيح.


- **2026-10-07** — **بلاغ فريق الموبايل: البحث 500 + الصفحة الرئيسية فاضية + حدود الطلبات.** migration + أمرين + 10 اختبارات (المجموع **1,612 كلهم خضرا**).

  - **🔴 `GET /search/commutes` كان بيرجع 500 "Latitude out of range: 1232"** على كل بحث في الكوريدور المزروع. السبب: الـ seeders كانت حاطة `route_polyline` ملزوق باليد (مثال مقصوص من توثيق الـ encoding) بيفك لخط عرض 1232. اتصلّح من تلات جهات: الـ seeders بتحسب المسار بنفس محرّك النشر · migration بتصلّح أي مسار مش مقروء موجود في الداتابيز من نقط الرحلة نفسها · **والبحث بيتخطّى رحلة مسارها مكسور ويسجّل warning بدل ما يوقّع الطلب كله** (وكمان حساب انحراف نقطة الالتقاء وكشف الخروج عن المسار). اتعمل mutation على التخطّي — الاختبار رجع 500.
  - **رسالة الـ 500 مابقتش بتسرّب نص الـ exception** — كانت مربوطة باسم البيئة (`staging` ≠ `production`) فبقت مربوطة بـ `APP_DEBUG`.
  - **🔴 `topMatches` كان فاضي دايمًا لحالة كاملة:** المطابقة كانت بتشتغل في اتجاه واحد بس — لما رحلة **تتنشر** ضد الطلبات المستنية. اللي يحفظ طلب على كوريدور فيه رحلات شغّالة بالفعل **عمره ما اتطابق معاها**. دلوقتي حفظ الطلب بيطابقه مع الرحلات الموجودة (job، من غير إشعار — هو لسه شايفها في البحث). `demands:match-existing` يتشغّل مرة على الطلبات القديمة.
  - **`nextJourney` فاضي:** الـ seeder حجز حسابات التجربة على أقرب رحلة **وقت الزرع**، واليوم ده عدّى. وطلبات الـ demo كانت بإحداثيات عشوائية (factory) مكتوب عليها "الرحاب ← القرية الذكية". **`demo:refresh`** بيرجّعهم على رحلة جاية ويصلّح طلباتهم ويطابقها — مرفوض في production.
  - **`RAFEEQ_RATE_LIMITS=off`** لبيئة التجربة: بيقفل حدود الـ OTP والبحث والمحادثة والبلاغات. **بيتجاهَل في `APP_ENV=production`** (اختبار)، والـ entrypoint بيحذّر وهو مقفول.

- **2026-10-06** — **Phase 8 — الشريحة الأولى: مسار الكاش.** أمرين مجدولين جداد (المجموع **١٢**) + إعدادين + كود خطأ + 13 اختبار (المجموع **1,602 كلهم خضرا**). **مفيش endpoint جديد.**

  **ليه دي الأولى:** كل الحجوزات النهارده كاش، ولحد النهارده **مفيش جنيه واحد اتسجّل** — الراكب بيدفع للسائق في العربية، ورسوم المنصة (٣٪) ماكانتش بتتسجّل على حد. ده مايحتاجش مزوّد دفع خالص.

  - **`payments:settle-cash` كل ربع ساعة:** بعد ما السائق يأكد إن الراكب ركب **بساعتين** (المهلة دي بتسيب وقت للسائق يكتشف إنه داس غلط، وللراكب يعترض) ومن غير اعتراض: صف `payments` (كاش، `settled_offline`، بالتقسيمة المتجمّدة من الحجز) + **رسوم المنصة كمديونية على السائق** في `driver_fee_ledger` (هو ماسك الأجرة كلها، فالرسم بيرجع منه — زي القرار بالظبط) + الحجز `paid`. **مرة واحدة بس** لكل حجز (مفتاح idempotency + اختبار).
  - **مابيتحصّلش:** قبل المهلة · على حضور متعترض عليه (والاعتراض بقى بيحط الحجز `disputed`) · على no-show (سياسة الإلغاء لسه ماتحسمتش، وتحصيل متخمّن فلوس من شخص حقيقي على افتراض). **اتعمل mutation على المهلة وعلى الحد — الاختبارات وقعت.**
  - **الـ ledger هو الحقيقة:** كاتب واحد (`DriverFeeLedgerWriter`) بيكتب الـ ledger والرصيد مع بعض تحت قفل على صف الرصيد، فـ`balance_after` صح حتى لو تسويتين خلصوا في نفس الثانية. والرصيد عمره ما بينزل تحت الصفر.
  - **حد المديونية (200 ج.م افتراضيًا، إعداد):** السائق اللي عليه أكتر **مايقدرش ينشر أو يرجّع رحلة** (`DRIVER_DEBT_LIMIT_REACHED`)، بس **رحلاته الحالية شغّالة** — بدء الرحلة مابيترفضش عشان الركاب مالهمش ذنب. والحد بيتقارن بالقيمة الحالية، فتغييره بيسري على الكل فورًا.
  - **`payments:reconcile-balances` كل ليلة:** بيقارن كل رصيد بمجموع الـ ledger — لو مختلفين بيكتب `critical` ويفشل، و**مابيصلّحش** (التصليح بيمسح العَرَض الوحيد للباج).

  **⚠️ ٣ حاجات محتاجة قرار منك:** (١) الحجز **أونلاين** بيتقبل النهارده ومفيش حاجة هتحصّله — **أقترح نرفضه** لحد ما يبقى فيه مزوّد دفع. (٢) حد المديونية: 200 ج.م (رقم الـ Bible) — ينفع؟ (٣) **سياسة الإلغاء والـ no-show** (رسوم؟ استرداد؟) — لسه مفتوحة من الـ Master Plan.

- **2026-10-06** — **Phase 9 — إلغاء اليوم الواحد ("Cancel today"، شاشة 23).** endpoint جديد `POST /v1/trips/{trip}/cancel` (المجموع **124**) + نوع إشعار جديد `trip_day_cancelled` (المجموع **١٨**) + 8 اختبارات (المجموع **1,589 كلهم خضرا**).

  **ليه كان مهم:** الأدوات الوحيدة كانت إيقاف أو أرشفة **الرحلة كلها** — فالسائق اللي تعبان يوم التلات يا يسوق، يا مايجيش ببساطة وحد واقف على بوابة الساعة ٧ الصبح. ودي أسوأ حاجة ممكن تحصل في المنتج.

  - **كل حاجة على اليوم بتتقفل مع بعض تحت قفل الرحلة:** الحجوزات `cancelled_by_driver` · المقاعد صفر · **مفيش ترقية من قايمة الانتظار** (مفيش رحلة يترقّوا عليها) · طلب يوم واحد لسه مستني على التاريخ ده بينتهي.
  - **كل راكب بيتبلّغ بالاسم والتاريخ — من غير السبب** (ممكن يكون شخصي، والإشعار على شاشة القفل). (فيه اختبار.)
  - **booking event بيسجّل السائق كفاعل** — ده السجل اللي درجة الثقة هتعدّه لما المعادلة تتحسم. مفيش عقوبة دلوقتي.
  - **مفيش فلوس** — كل الحجوزات كاش لحد Phase 8. لما الدفع الأونلاين ييجي: يوم السائق لغاه = رد كامل.
  - **اليوم الملغي بيفضل ملغي:** مايتحجزش، مايبدأش، ومايتولّدش تاني (الـ unique index على اليوم + اختبار). وبعد ما الرحلة تبدأ `TRIP_NOT_CANCELLABLE` — إنهاء رحلة شغّالة ليه مسار تاني.

  **Phase 9 كده خلصت.**

- **2026-10-06** — **قرارات المنتج اتطبّقت.** مفيش endpoint جديد؛ كود خطأ جديد واحد.

  - **الرسوم:** بتتخصم من السائق، ٣٪ — **ده كان التنفيذ أصلًا** (`price = fee + driver_amount`)، فالتغيير: الإعداد `booking.platform_fee_percent` **اتفتح** في صفحة الإعدادات (كان مقفول "مستني قرار الرسوم")، والخريطة (8.1) ودليل الموبايل اتحدّثوا — **شاشتين 12 و24 محتاجين نص جديد** من فريق الموبايل. الحجز بيجمّد الرسم وقت الموافقة، فتغيير النسبة بيأثر على الحجوزات الجاية بس (فيه اختبار). ⚠️ النسبة بأرقام صحيحة بس (الإعدادات integer) — لو احتجت ٢.٥٪ قولّي. **Phase 8 كده مفكوكة.**
  - **الأرقام في المحادثة بتترفض:** `422 CHAT_CONTACT_INFO_NOT_ALLOWED` ومفيش حاجة بتتحفظ ولا إشعار بيتبعت (فيه اختبار). الرفض بعد فحص النافذة والحظر، عشان الرد مايكشفش حاجة عن محادثة مقفولة. `containsContactInfo` فاضل في الشكل (دايمًا `false` للجديد).
  - **البطايق ومستندات العربيات:** ٩٠ يوم من الرفع، و**بقت إعداد** (`verification.document_retention_days`، من ٣٠ لـ٧٣٠) — كانت `90` مكتوبة في الكود في مكانين.
  - **سجل تدقيق الأدمن: سنتين** — اتضاف لـ `model:prune`. ⚠️ لو صلاحية الـ Bible (`SELECT, INSERT` بس) اتطبّقت في الإنتاج، الـ scheduler محتاج يوزر عنده `DELETE` (في DEPLOYMENT).
  - **إلغاء اليوم الواحد:** السائق يقدر — ده الـ PR الجاي.

- **2026-10-06** — **Phase 15 — مدد الاحتفاظ في ERD §18.** `model:prune` مجدول كل يوم ٤:٤٥ص + 11 اختبار (المجموع **1,578 كلهم خضرا**).

  الـ ERD بيدّي عمر لكل جدول، وماكانش فيه حاجة بتنفّذ أي واحد: **أكواد الدخول ٧ أيام · الإشعارات ٩٠ يوم · محادثات الرحلات ١٢ شهر · webhooks الدفع ٩٠ يوم · سجل الأمان ٢٤ شهر.** المدد في `config/rafeeq.php` مش `platform_settings` بقصد: دي سياسة قانونية وخصوصية، مش ضبط — زرار في الداشبورد مايصحّش يطوّل مدة احتفاظنا برسايل الناس بهدوء.

  **🔴 الفخ اللي اتقفل:** `model:prune` من غير `--model` بيدوّر في `app/Models` بس، وكل موديلاتنا في `app/Domains` — يعني كان هيشتغل كل ليلة، **مايلاقيش ولا موديل، ويقول نجح**. الموديلات متسمّية في الجدولة، وفيه اختبار بيتأكد إن كل واحد فيهم موجود في الأمر (شلت `Message` من القايمة والاختبار وقع).

  **حذف رسالة مابيمسحش دليل:** البلاغ عن رسالة بينسخ نصها في البلاغ نفسه (والبلاغات ٧ سنين).

  **⚠️ مش متنفّذ بقصد — `admin_actions` (٢٤ شهر في الـ ERD):** البلاغات بتتحفظ **٧ سنين**، يعني بعد سنتين "مين قفل البلاغ ده وليه" هيتمسح والبلاغ نفسه لسه موجود — وده السؤال اللي ممكن محامي يسأله. التعارض ده محتاج قرار قبل ما سجل التدقيق يتمسح. ومفيش حاجة هتتمسح منه قبل ٢٠٢٨ أصلًا، فمفيش استعجال.

- **2026-10-06** — **Phase 15 (بداية) — CI + وعود الاحتفاظ + طلبات الركوب المنتهية.** ٣ حاجات كانت مكتوبة "⛔" في `DEPLOYMENT.md` ومش محتاجة قرار. أمرين مجدولين جداد (المجموع **٩**) + migration واحدة + 14 اختبار (المجموع **1,567 كلهم خضرا**). **مفيش endpoint جديد.**

  - **CI** (`.github/workflows/tests.yml`): Pint + كل الاختبارات على **MySQL 8.0** مع كل PR وكل push على `main`. بالتوازي (٤ عمليات، داتابيز لكل واحدة) — **٤.٤ دقيقة بدل ١٦**، اتجرّب محليًا الأول. PHPStan مش فيه لأنه لسه بينهار بصمت (مكتوب في DEPLOYMENT).
  - **🔴 `files:purge-expired`** — `purge_after` كان بيتكتب على كل بطاقة ورخصة وصورة بلاغ **ومحدش بينفّذه**، والعضو **بيتعرض له التاريخ** في التطبيق ("لحد إمتى بتحتفظوا بالصورة دي"). دلوقتي كل يوم ٤:٣٠ص: **الملف بيتمسح والصف بيفضل بالهاش** و`purged_at` — "إيه اللي كان مرفق بالبلاغ ده" ليه إجابة حتى بعد ما الصورة تروح.
    - **حجزين:** مستند **لسه تحت المراجعة** مابيتمسحش (مسح الرخصة اللي المراجع هيفتحها بيحوّل قاعدة خصوصية لسبب رفض) · **دليل على بلاغ مفتوح أو متصعّد مابيتمسحش** مهما كان تاريخه — بلاغ راح للشرطة وقت ما تاريخه عدّى هو بالظبط اللي صوره لازم تفضل؛ بيتمسح أول ليلة بعد ما البلاغ يتقفل. (شلت كل حجز والاختبارات وقعت.)
    - الموظف اللي يفتح ملف اتمسح بياخد **410** برسالة إنه اتمسح في ميعاده (مش 404 كأنه ضايع)، والعضو بياخد 404 على مستنده.
  - **`demands:expire`** كل ساعة — المطابقة بتتجاهل الطلبات المنتهية بالتاريخ أصلًا، بس قايمة الراكب كانت بتقول "نشط" للأبد.

  **⚠️ قرار جديد:** الـ ERD §18 والـ Bible بيقولوا البطايق تتمسح "**٩٠ يوم بعد المغادرة**"، والكود من Phase 3 بيكتب "**٩٠ يوم بعد الرفع**". الـ job بينفّذ التاريخ المكتوب على الصف. الفرق: بعد الرفع = خصوصية أكتر (عضو نشط من سنة مافيش بطاقته عندنا)؛ بعد المغادرة = نقدر نرجع للبطاقة في تحقيق احتيال. **لو عايز "بعد المغادرة"، دي migration بتصفّر التاريخ وتحطّه وقت حذف الحساب — قولّي.**

- **2026-10-05** — **Phase 13 — آخر شريحة: المرافقة الليلية + فتح المستندات والأدلة.** صفحة جديدة (`/admin/escort`) + مسارين لفتح الملفات + صلاحية جديدة (`safety.view_evidence`) + أمر مجدول جديد (`escort:arm-tonight`) + ٣ إعدادات جديدة في الكتالوج + 34 اختبار (المجموع **1,553 كلهم خضرا**). **مفيش endpoint جديد للموبايل.**

  **فتح الملفات — 🔴 كانت فجوة حقيقية:** صلاحية `verification.view_document` كانت موجودة **ومحدش بيستخدمها** — الطابور بيقول "البطاقة — اترفعت" والمراجع بيوافق على هوية **من غير ما يقدر يشوفها**. والأدلة على البلاغات نفس الكلام: بتتعد ومابتتفتحش.
  - **صلاحية لكل نوع ملف**، بتتفحص على الطلب نفسه: شوف الطابور ≠ فتح اللي فيه. الأدلة ليها صلاحية لوحدها (`safety.view_evidence` — مسؤول الأمان بس)، لأن بلاغ تحرش ممكن يكون فيه صور الشخص اللي بلّغ.
  - **كل فتح بيتسجل** في `admin_actions` — "مين شاف بطاقتي" سؤال من حق العضو يتجاوب عليه.
  - **ملف ماعداش فحص الفيروسات مابيتعرضش لأي حد** (404 حتى للـ super admin).
  - **🔴 الهاش بيتفحص وقت العرض:** ملف بايتاته مش مطابقة للهاش اللي اتاخد وقت الرفع **بيترفض (409) ومابيتعرضش** — دليل متعدّل بيتقدّم كأنه الأصلي أسوأ من مفيش، والتعارض نفسه هو اللي التحقيق محتاج يعرفه. (شلت الفحص والاختبار وقع.)
  - **مفيش كاش في أي حتة** (`no-store`) و`nosniff` وinline بس — وبالجلسة مش برابط موقّع: رابط بيشتغل من غير الجلسة هو رابط بيشتغل لما يتلزق في حتة تانية.

  **المرافقة الليلية — بالتوصيتين اللي في الخريطة (8.0.1):**
  - **"مسلّح" حقيقة عن الوقت مش عمود.** الكوريدور مسلّح طول ما فيه نافذة بتغطي الدقيقة دي — **مفيش كتابة في `corridors.status`** (حالة حد بيحطها هي حالة حد بينسى يشيلها، وتاني يوم كوريدور مكتوب عليه "مسلّح" ومحدش بيراقب أسوأ من واحد مش مكتوب عليه حاجة) **ومفيش صف في `safety_events`** (ده سجل حاجات حصلت لأعضاء، ومراقبة كوريدور ماحصلتش لحد). اختبار لكل واحدة.
  - **`escort:arm-tonight`** كل يوم ٨:٤٥م القاهرة: نافذة لكل كوريدور من ٩م لـ٥ص (الساعات في الإعدادات). **idempotent** — يتشغّل مرتين يسلّح مرة، ومابيحطش نافذة فوق واحدة اتفعّلت يدوي (رجّعت الحارس والاختبارين وقعوا). "الليلة" بتتحسب بتوقيت القاهرة: الساعة ٢ص هي الليلة اللي بدأت امبارح.
  - **التسليح والإيقاف اليدوي بسبب إجباري** في سجل التدقيق — "ليه اتسلّح" و"ليه اتوقّف بدري" هما السؤالين اللي هيتسألوا لو حصل حاجة الليلة دي. اليدوي من ساعة لـ١٢، والإيقاف بيحتفظ بالصف بوقت نهايته الحقيقي.
  - **كل رحلة بتبدأ على كوريدور مسلّح بتتعد** (`trips_covered`، زيادة atomic مش قراية وكتابة) وبتظهر بشارة **"مرافقة ليلية"** في الرحلات المباشرة، وكارت جديد في الداشبورد: كام كوريدور مسلّح وكام رحلة اتغطّت الليلة. (شلت العدّ والاختبار وقع.)
  - **التطبيق مش بيتغيّر** — المرافقة هي إن المكتب بيراقب أكتر، مش فيتشر العضو بيشغّله.

  **Phase 13 كده خلصت كل اللي مش محجوز:** فاضل المدفوعات (مستنية قرار الرسوم — Phase 8) والكوريدورات (Phase 14).

- **2026-10-05** — **Phase 12 — الشريحة التالتة: باقي الإشعارات.** ٥ أنواع جديدة (المجموع **١٧**) + أمر مجدول جديد (`ratings:send-reminders`) + 6 اختبارات (المجموع **1,519 كلهم خضرا**). **مفيش endpoint جديد.**

  - **طلب التقييم لما الرحلة تخلص** (الفصل 9 بالنص: "بعد دقايق الاتنين بيوصلهم: رحلة النهارده كانت عاملة إزاي؟"). الراكب لكل حجز، و**السائقة مرة واحدة للرحلة** مش مرة لكل راكب — تلات إشعارات متطابقة لصبح واحد هي إزاي الإشعارات بتتجاهل.
  - **تذكير آخر يوم في مهلة التقييم**، مرة واحدة لكل حجز (وللسائقة لكل رحلة)، لحد مايكون قيّم بالفعل. **ليه موجود:** التصميم الأعمى بيكشف التقييم لما الاتنين يقيّموا **أو** المهلة تخلص — فاللي مابيقيّمش بيخبّي تقييم الطرف التاني لآخر المهلة، وأهدى طريقة تمنع مراجعة سيئة إنك ماتكتبش واحدة. التذكير هو الموازن الأمين. **مرة واحدة بس** متحققة من الصندوق نفسه، فالأمر بيشتغل كل ساعة من غير ما يكرر (رجّعت الحارس ده واختباره وقع). اتضاف لجدول `DEPLOYMENT.md` ولاختبار `BackgroundWorkTest`.
  - **"فيه رحلة مناسبة لطلبك"** — من Phase 6 والمطابقة بتكتب صف في `match_notifications` **ومحدش كان بيتقاله**. ده كان الغرض كله من "احفظ الطلب ده؟".
  - **إلغاء الحجز** بيوصل للطرف التاني — **من غير السبب** (ممكن يكون شخصي، والإشعار على شاشة القفل)، واللي لغى مابيتقالوش اللي هو لسه عامله. **والإلغاء الجماعي مابيبعتش** (غياب مخطط لأسبوعين، أو ترك المجموعة): بيلغي أيام كتير في لوب، وعشر إشعارات متطابقة للسائقة على قرار واحد هي إزاي الإشعارات بتتجاهل — دول بيظهروا في حضور المجموعة وغياباتها أصلًا. **الـ suite الكامل هو اللي مسك ده**: أول نسخة كانت بتعمل lazy-load للرحلة جوه اللوب (المشروع strict) و١٠ اختبارات مجموعات وقعت.

  **🔴 المشاركة التلقائية للرحلة لسه مقفولة — والسبب اتحدد بدقة دلوقتي:** جهة الطوارئ عادةً **مالهاش التطبيق ولا حساب**، فالصندوق اللي اتعمل مش بيوصلها. الرابط لازم يتبعت **لرقم تليفونها لحظة إنشائه** (التوكن بيرجع مرة واحدة)، يعني محتاج **مزوّد SMS أو واتساب**. يعني ده **نفس قرار مزوّد الـ push** — لما تحدد هتبعت من إيه، الاتنين يتعملوا مع بعض. دليل الموبايل اتحدّث بالسبب الجديد.

  **Phase 12 كده خلصت كل اللي مش محتاج مزوّد.**

- **2026-10-05** — **Phase 12 — الشريحة التانية: محادثة الرحلة.** ٣ endpoints (المجموع **123**) + ٤ إعدادات جديدة في الكتالوج + 20 اختبار (المجموع **1,519 كلهم خضرا**).

  **الـ prototype مافيهوش شاشة محادثة خالص** — المدخل الوحيد المتصمم هو **زرار Message جنب Call في شاشة عدّاد انتظار السائقة (41)**. وده بالظبط اللي الفصل 11 بيقوله: توضيح نقطة الالتقاء، "وصلت"، تأخير بسيط — و"مش للمراسلة طويلة المدى". فاتبنت على المقاس ده: **محادثة لكل حجز، بين راكب اليوم ده وسائقته، مفتوحة حوالين الرحلة بس.**

  **قرارات حاسمة:**
  - **النافذة بتاعة الرحلة مش الحجز.** الفصل بيقول "تفتح بعد تأكيد الحجز" — بالحرف، عضو دائم (حجز لكل يوم لمدة شهر) كان هيبقى عنده ٣٠ محادثة مفتوحة، يعني بالظبط المراسلة الطويلة اللي نفس الفصل بيمنعها. فبقت: **تفتح قبل القيام بـ٢٤ ساعة، وتتقفل بعد ما الرحلة تخلص بساعتين** ("نسيت الشمسية في عربيتك") — ولو محدش قفل الرحلة، بعد القيام بـ١٢ ساعة + الساعتين. الحجز الملغي مالوش محادثة. **بتتحسب مش بتتخزن**، فتغيير إعداد بيحرّك كل النوافذ مرة واحدة.
  - **المحادثة بتتعمل مع أول رسالة** مش وقت التأكيد — وإلا ٣٠ صف فاضي في الشهر لكل عضو محدش كتب فيهم.
  - **🔒 الحظر بيرجّع نفس `CHAT_NOT_OPEN` بتاع النافذة المقفولة بالظبط.** "مش هتقدر تبعتلها لأنها حظرتك" هي إنك تقوله إنه اتحظر.
  - **🔒 الإشعار بيقول مين كتب، عمره ما بيقول إيه.** النص كان هيظهر على شاشة القفل — و"كلمني على ٠١٠١…" على شاشة قفل حد هو الرقم متشارك مع أي حد ماسك الموبايل.
  - **الأرقام والإيميلات مسموحة ومتعلّمة (`containsContactInfo`) مش مرفوضة** — ده قراءة السكيمة نفسها: عمود بيسجّل "الرسالة فيها رقم" موجود لأن الرسالة اتحفظت. الكاشف بيفهم الأرقام العربية والمسافات والشُرط و+20. التطبيق بيحذّر المستلم قبل ما يستخدمه، لأن رقم اتشارك هنا بيسيب حماية المنصة وراه (الحظر، مكتب الأمان، سجل الرحلة). **لو حابب يترفض بدل ما يتعلّم، ده سطر واحد — قولّي.**
  - **مفيش user id في الرد** — `mine: true/false` بدله، لأن فيه شخصين بس.
  - **فتح المحادثة = قرايتها** (رسايل الطرف التاني بتتعلّم مقروءة) — نداء منفصل كان هيبقى حاجة زيادة الكلاينت ينساها.
  - **الإبلاغ عن رسالة بيعمل بلاغ عادي** في مكتب الأمان (بـSLA ومسؤول ورد) وفيه نص الرسالة — مش علامة على صف محدش بيقراه. للمستلم بس.
  - **المحادثة في طبقة `active` + توثيق** زي الحجوزات نفسها — العضو الموقوف بيفضل يشوف الصندوق بس مابيبعتش رسايل جديدة.

  **الناقص من Phase 12:** مزوّد الـ push (مستني قرارك) · المشاركة التلقائية للرحلة · تذكير التقييم · إشعار المطابقة لطلب محفوظ.

- **2026-10-05** — **Phase 12 — الشريحة الأولى: الإشعارات.** ٤ endpoints (المجموع **120**) + `Notifier` واحد + ٩ أنواع إشعار من أحداث حقيقية + توصيل push عبر queue + 19 اختبار (المجموع **1,519 كلهم خضرا**).

  **ليه:** لحد النهارده **كل حاجة كانت pull-only.** السائقة تعرف إن فيه طلب مقعد لما تفتح الشاشة، واللي بعت استغاثة مايعرفش إن حد استلمها غير لما يحاول يلغيها ويترفض.

  **قرارات حاسمة:**
  - **🔒 `Notifier` الطريق الوحيد**، فتلات قواعد بتتطبق في كل حتة مرة واحدة: (١) **صف الصندوق بيتكتب جوه transaction الحدث** — لو الموافقة اترجعت، "مقعدك اتأكد" بيترجع معاها (فيه اختبار) · (٢) **الـ push بعد الـ commit على الـ queue** (`afterCommit`) — موبايل بيرن على موافقة الداتابيز رفضتها نفس الكدبة بصوت أعلى، وخدمة push بطيئة ماينفعش تمسك قفل مقعد · (٣) **الكلام بلغة المستلم** مش اللي عمل الحدث.
  - **🔴 الاستغاثة الصامتة عمرها ما بتعمل push** — الصندوق بس. موبايل بيرن في عربية فيها الشخص اللي الاستغاثة عنه هو الحاجة الوحيدة اللي الإنذار الصامت وعد إنها مش هتحصل. (رجّعت السطر ده واختباره وقع.)
  - **الأمان مابيتقفلش** (الفصل 11) — و`false` متخزنة للأمان **بتتجاهل** مش بس بتترفض في الـ endpoint، فصف اتكتب بأي طريقة تانية برضه مايسكتهوش. **والتسويق مقفول لحد ما العضو يفتحه** — الاشتراك الافتراضي في كلام المنصة عن نفسها هو الجنب الغلط من الموافقة.
  - **رفض كامل للطلب لو فيه محاولة تقفل الأمان** بدل ما يطبّق الباقي ويسيبه بالسكوت — وإلا التطبيق يعرض مفتاح "مقفول" لحاجة لسه شغالة.
  - **🔒 مفيش رقم ولا عنوان ولا اسم كامل في نص أي إشعار** — الإشعار بيظهر على شاشة القفل لأي حد ماسك الموبايل. الاسم الأول بس. وملاحظة السائقة لما ترفض **مابتتكررش** في الإشعار (ممكن تكون شخصية).
  - **الأفعال العربي مش متصرّفة على `:name`** ("طلبك اتقبل في رحلة :name" مش ":name وافق") — السواقين ستات ورجالة والعربي بيفرق.
  - **المصعَّد مابيبلّغش المبلّغ** — التصعيد داخلي؛ بيتبلّغ لما يتحل أو يتقفل بس.
  - **الصندوق في الطبقة `signed-in` مش `active`** — العضو الموقوف لازم يقدر يقرا الإشعار اللي بيقوله إنه اتوقف.
  - **صفوف الـ push هي سجل التوصيل** (صف لكل موبايل) ومش بتظهر في الصندوق. `sent_at` لما المزوّد يقبل، و`failed_reason` لما لأ — **من غير رسالة الـ exception** لأن مزوّد ممكن يرجّع الطلب في الخطأ والطلب فيه توكن الموبايل (فيه اختبار).

  **⚠️ محتاج قرار منك: مزوّد الـ push.** الـ pipeline كامل بس **مفيش مزوّد** (FCM/APNs محتاجين مشروع Firebase وcredentials). لحد ما يتحدد: كل push بيتسجل `no_push_provider` **بدل ما يدّعي إنه اتبعت**، والصندوق شغال عادي، وفريق الموبايل يعمل polling. و`LogPushSender` **مابيرفضش يشتغل في الإنتاج** عكس `LogOtpSender` بقصد: غياب SMS بيكسر الدخول، غياب push بس بيخلّي الموبايل مايرنّش.

  **الناقص من Phase 12:** محادثة الرحلة (`conversations`/`messages` موجودين من Phase 1) · المشاركة التلقائية للرحلة (`auto_share_trips`) · تذكير التقييم · إشعار المطابقة لطلب محفوظ · إشعار الإلغاء.

- **2026-10-05** — **Phase 13 — الشريحة الرابعة: الداشبورد وسجل التدقيق والإعدادات.** ٣ صفحات + كتالوج الإعدادات + migration لعمود في `admin_actions` + 38 اختبار (المجموع **1,519 كلهم خضرا**). الداشبورد بقى **٧ من ٩ أقسام**؛ الاتنين الفاضلين مستنيين مراحل تانية (المدفوعات ← Phase 8، الكوريدورات ← Phase 14).

  **🔴 الإعدادات — النص التاني من معيار #11 اللي عمره ما اتبنى.** من Phase 0 والقاعدة "مفيش رقم سحري، كل رقم في `platform_settings`"، وكل كلاس إعدادات بيقرا الجدول الأول — بس **مفيش حاجة غير الـ console كانت بتكتب فيه**. يعني كل الأرقام اللي اتقال عليها "قابلة للتعديل من الداشبورد" ماكانتش قابلة لحاجة.
  - **`SettingsCatalogue` قايمة بيضا، والصفحة مابتكتبش أي مفتاح بره منها.** الجدول key-value بيتقرا بالاسم، فصفحة بتكتب أي مفتاح كانت هتسمح لغلطة كتابة إنها تعمل إعداد محدش بيقراه (والحقيقي يفضل زي ما هو).
  - **🔴 اختبار بيمسح الكود كله ويقارن:** أي مفتاح بيتقرا ومش في الكتالوج = رقم محدش يقدر يظبطه؛ أي مفتاح في الكتالوج ومحدش بيقراه = خانة بتغيّر ولا حاجة. **٤٠ مفتاح** طالعين من الكود فعلًا (تجميعي الأولاني بـ grep لقى ٢٩ — مفاتيح الدخول بتلات مستويات كانت فايتاه، وده بالظبط ليه ده اختبار مش قايمة مكتوبة بالإيد). وكمان بيتأكد إن كل افتراضي جوه حدوده وله اسم بالعربي والإنجليزي.
  - **حدود آمنة لكل رقم** — حاجز مش توصية: احتفاظ ٩ أيام بدل ٩٠، أو OTP عايش ١٢٠٠٠ ثانية، بيترفضوا بدل ما ينزلوا. وأزواج لازم تفضل مترتبة (أقل سعر < أعلى سعر — العكس كان هيخلّي كل رحلة مستحيل تتنشر).
  - **٣ مقفولين بسبب مكتوب على الشاشة:** طول الـ PIN وطول كود الـ OTP (تطبيق الموبايل مبني عليهم — تغييرهم من الداشبورد بيكسر شاشة الإدخال عند كل الناس) · **رسوم المنصة** (مستنية قرار 8.1).
  - **"رجوع للافتراضي" بيمسح الصف** مش بيكتب القيمة الافتراضية — عشان لو الافتراضي اتغير في الكود بعدين، النسخة دي تمشي معاه.
  - كل تغيير وكل رجوع **بسبب إجباري** في `admin_actions` بالقيمة قبل وبعد. وsuper admin بس.

  **سجل التدقيق:** قراءة بس، فلتر بالمجال والموظف و**معرّف السجل** (ده اللي بيجاوب "إيه اللي حصل للعضو ده"). **هاشات الـ IP والمتصفح مش معروضة** — موجودة للمقارنة، وطباعتها بتخلّي أي screenshot للصفحة يشيلها لمكان تاني.
  - **migration:** `admin_actions.entity_id` كان عمود ULID — والإعداد مفتاحه اسمه (`auth.rate_limits.otp_verifications_per_challenge_per_minute`) مش ULID وأطول منه. من غير التوسيع **تغيير الإعدادات ماكانش هيتسجل في التدقيق خالص**.

  **الداشبورد:** كارت لكل طابور مسموح للموظف يفتحه، كل كارت لينك لصفحته، و**كل كارت بيعدّ بنفس الكود اللي الصفحة بتعدّ بيه** (`SafetyCaseQueue` · `LiveTripBoard` · `MemberDirectory`) — داشبورد بيقول ٣ فوق صفحة بتعرض ٤ بيعلّم الناس يبطلوا يصدّقوه. **مفيش رسوم بيانية ولا نسب مقارنة** زي "+11% عن الأحد اللي فات" اللي في الـ prototype: دي تحليلات Phase 14 ومحتاجة events مش موجودة، فالنهارده كانت هتبقى أرقام متألفة. **والدخول بقى بيفتح على الداشبورد** لأي حد عنده كارت — والشريط الأحمر بتاع الاستغاثة موجود عليه، فمكتب الأمان مابيخسرش حاجة.

  **باج اتكشف وأنا بشوف الصفحة في المتصفح:** كارت التوثيق كان بيقول **"24" وتحتها "الطابور فاضي"** — الصفوف القديمة مالهاش `submitted_at` فـ"الأقدم مستني" مش معروف، والكود كان بيقع على رسالة الطابور الفاضي. اتصلّح وعليه اختبار.

  **الناقص من Phase 13:** escort mode · فتح ملفات الأدلة · المدفوعات (Phase 8) · الكوريدورات (Phase 14). **Phase 12 (الإشعارات والمحادثة) بقت أهم حاجة مش محتاجة قرار** — كذا حاجة مستنياها: الإشعار لما حد يستلم الاستغاثة، المشاركة التلقائية، تذكير التقييم، إشعار المطابقة.

- **2026-10-05** — **Phase 13 — الشريحة التالتة: الأعضاء والإيقاف برقم قضية.** صفحة `/admin/members` + جدول `account_suspensions` + شاشة 35 بقت كاملة من الـ API + ٣ ثغرات في تطبيق الإيقاف اتقفلت + 22 اختبار.

  **ليه دي:** لحد النهارده **مفيش حاجة في المنصة بتوقف حساب**. `account.active` كان بيطبّق حالة مفيش غير الاختبارات بتعملها، وشاشة 35 مكانش ليها رقم قضية ولا "تحديث متوقع" لأن الفعل اللي بيكتبهم مكانش موجود.

  **قرارات حاسمة:**
  - **جدول لوحده مش أعمدة على `users`.** `account_status` بيقول **هل** الحساب موقوف؛ الجدول بيقول ليه، مين، رقم القضية، والمراجعة إمتى. والإيقاف التاني لنفس الشخص بعد شهر صف تاني — **سجل عدد مرات الإيقاف هو الجدول نفسه**. ومابيتمسحش (`PreventsDeletion`)، الرفع بيملا `lifted_*` بس.
  - **رقم القضية عشوائي (`RF-` + ٦ أرقام) مش متسلسل** — المتسلسل بيقول لأي حد معاه رقم المنصة أوقفت كام حساب.
  - **🔒 العضو بيشوف فئة، عمره ما بيشوف الملاحظة.** الملاحظة مكتوبة للملف ("المبلّغة زميلتها القديمة، شوفوا لو فيه ضغينة") وممكن تسمّي اللي بلّغ؛ اللي العضو بيقراه لازم يتعرض لأي حد **بما فيهم الشخص اللي البلاغ عنه**. أربع فئات (`safety_report` · `identity_check` · `payment_issue` · `policy_breach`) والجملة بلغة الطلب. فيه اختبار بيتأكد إن الملاحظة مش في رد `/auth/me`.
  - **`users.suspension_reason` كان موجود من Phase 1 ومحدش بيكتبه** — بقى بيتخزن فيه الكود، و`suspensionReason` في الـ API بقى الجملة المترجمة. تغيير المعنى آمن لأنه عمره ما اتملى قبل كده.
  - **المهلة بتتكتب على الصف وقت الإيقاف** زي SLA البلاغ (`admin.suspension_review_hours` = ٢٤) — عضو اتقاله ٢٤ ساعة يفضل ٢٤ حتى لو الإعداد اتغير. والمتأخرة بتطلع **أحمر في الصفحة وبادج على الـ nav** — حساب اتجمّد واتنسى هو بالظبط الفشل اللي الرقم ده موجود عشان يبينه.
  - **الإيقاف مابيعملش logout.** الشاشة نفسها بتتعرض لحد داخل ("مجموعتك لسه شايفة حضورك")، والـ middleware كان متكتب أصلًا عشان مايرميش الجلسة ويخبّي السبب.
  - **الإيقاف مابيلغيش الأيام المحجوزة مع سائق موقوف** — مين بيسترد وهل بتتحسب على حد هو نفس قرار إلغاء اليوم الواحد المفتوح (8.6). بدل كده **الشاشة بتقول للموظف قبل ما يأكد** "السائق ده عنده ركاب في ٣ أيام جاية — الإيقاف مش بيلغيهم، كلّمهم". قرار نتيجته الأكبر مش ظاهرة لحظة اتخاذه مش قرار اللي أخده.
  - **🔒 الرقم بيتبحث بيه كامل ومابيتعرضش أبدًا** (`+20 11 *** 3344`). الدعم محتاج يلاقي "مين اللي بيكلمني"، بس صفحة فيها أرقام كل الأعضاء هي دفتر تليفونات المنصة، والداشبورد بيتصوّر وبيتساب مفتوح.
  - **بلاغ يتربط بإيقاف بس لو البلاغ عن نفس الشخص.**
  - **حالات الأمان بقى فيها "افتح العضو"** على أي بلاغ عن حد — ده مسار "Freeze driver account" اللي في الـ prototype، بس بالإيقاف الحقيقي برقم قضية مش زرار مستقل.

  **🔴 ٣ ثغرات حقيقية في تطبيق الإيقاف — كانت هتظهر أول ما أول إيقاف يحصل:**
  1. **البحث كان بيفحص بروفايل السائق بس مش حسابه.** سائق حسابه موقوف كانت رحلاته **فاضلة في نتايج البحث وبتقبل طلبات مقاعد** محدش يقدر يرد عليها ولا يقوم بيها. `HardFilters::requireApprovedDriver` بقى بيفحص الاتنين — وده بيغطي البحث وطلب المقعد بالـ id مع بعض لأنهم بيشاركوا نفس الفلتر.
  2. **`assertDriverStillEligible` نفس الحكاية** — وده اللي بيستخدمه الـ roll-forward الليلي، فكان هيفضل يحجز أعضاء على أيام جديدة مع سائق موقوف.
  3. **الـ roll-forward كان هيفضل يحجز لراكب موقوف** أيام جديدة كل ليلة — يعني الحجز نيابة عن حد المنصة لسه موقفاه من الحجز. الأيام المحجوزة قبل الإيقاف فاضلة (الشاشة بتوعد بكده)، الجديدة لأ.

  الاختبارات اتأكدت إنها بتمسك ١ و٣ فعلًا: رجّعت كل تصليح لوحده واختباره وقع.

  **ملاحظة:** أي صلاحية جديدة محتاجة migration زي `sync_admin_role_permissions` — الشريحة دي مضافتش صلاحيات (`member.view` و`member.suspend` موجودين من الأول).

  **الناقص من Phase 13:** المؤشرات (DASHBOARD) · escort mode · سجل التدقيق · الإعدادات · فتح ملفات الأدلة · المدفوعات (مستنية Phase 8) · الكوريدورات.

- **2026-10-05** — **Phase 13 — الشريحة التانية: الرحلات المباشرة وحالات الأمان.** صفحتين Livewire (`/admin/trips` و`/admin/safety`) + صفحة دخول بتختار حسب الدور + شريط استغاثة على كل الصفحات + صلاحية جديدة `trip.view` + إعداد جديد + data migration + 48 اختبار (المجموع **1,519 كلهم خضرا على MySQL 8**). **مفيش ولا endpoint جديد للموبايل** (D4)، بس `respondedAt` بتاع الاستغاثة (اللي التطبيق بيعرفه النهارده من رفض الإلغاء بس — مفيش endpoint يقرا الاستغاثة تاني، وده ناقص لـ Phase 12) و`resolution` في `GET /v1/incidents/{id}` بقوا لأول مرة بيتملوا فعلًا.

  **ليه دول قبل أي حاجة تانية في الداشبورد:** من Phase 11 والاستغاثة بتتسجل **ومحدش بيقراها**. `first_touch_at` — اللي الـ Bible بيسميه "مؤشر الأداء الأهم" — كان مستحيل يبقى غير `null`، وتطبيق العضو مكانش يقدر يقول غير "محدش رد". ده كان أخطر ناقص في المنتج كله، مش في الداشبورد بس.

  **قرارات حاسمة:**
  - **الاستلام خطوة لوحدها، والإقفال خطوة تانية، والتانية مرفوضة من غير الأولى.** "أنا ماسكها" بيكتب `first_touch_at` لحظة ما الموظف يبدأ — مش وقت ما يقفل الحالة. لو الإقفال كان بيملاه، زمن الاستجابة كان هيقيس الأوراق مش الاستجابة.
  - **🔴 الاستلام لأول موظف بس، تحت `lockForUpdate`.** اتنين بيمدّوا إيدهم لنفس الاستغاثة في نفس الثانية مايتقالهمش الاتنين إنها بتاعتهم — كل واحد هيقعد مستني التاني يتصل. التاني بياخد `SOS_ALREADY_ACKNOWLEDGED`. ودوسة تانية من نفس الموظف مش خطأ.
  - **الإقفال مش محصور في اللي استلم.** الوردية بتخلص، واستغاثة محدش يقفلها غير شخص واحد بعينه هي استغاثة بتفضل مفتوحة طول الليل. سجل التدقيق بيقول مين قفل.
  - **🔴 `incidents.resolution` مش ملاحظة داخلية** — `IncidentResource` بيرجّعها للمبلّغ **حرفيًا**. يعني اللي الموظف بيكتبه وهو بيحل أو بيقفل هو رسالة لحد ممكن يكون اتعرض لتحرش، والشاشة بتقول كده تحت الخانة بالنص. سبب **التصعيد** داخلي ومابيوصلش له (فيه اختبار بيتأكد من الـ API نفسه مش من الداتابيز).
  - **البلاغات مترتبة بالمهلة بس، مش بالخطورة.** المهلة أصلًا اتكتبت من الخطورة وقت البلاغ (ساعة للتحرش، ٣ أيام لحاجة ضايعة). الترتيب بالخطورة الأول كان هيحط بلاغ حرج اتعمل من دقيقة قبل بلاغ عالي **عدّى ميعاده** — والمتأخر هو الوعد اللي بيتكسر دلوقتي.
  - **المصعَّد مابيرجعش لقيد المراجعة** (`IncidentStatus::canTransitionTo` — أول state machine على البلاغات). نزوله كان هيدفنه وسط العادي.
  - **كل خطوة بتتكتب مرتين:** `admin_actions` (الموظف عمل إيه) و`safety_events` كـ `admin_intervention` (إيه اللي حصل للعضو الليلة دي، في الجدول اللي مابيتمسحش). سؤالين مختلفين، وقارئ أي واحد فيهم مايحتاجش التاني.
  - **الـ Actions في دومين Admin مش Safety** — لأن الداشبورد بس هو اللي يوصلها (D4)، و`OpenApiDocumentTest` بيستثني الدومين ده بالمسار. لو كانت في Safety، الاختبار كان هيطلب أكوادها الجديدة في عقد `/v1`.
  - **الشريط الأحمر على كل صفحة** لأي حد معاه `safety.view` — استغاثة اتبعتت والموظف بيراجع طلب سائق لازم تبان على الشاشة اللي هو بصص فيها. **ومش على صفحة الأمان نفسها:** الـ layout بيترسم مرة مع التنقل والـ polling بيعيد رسم الصفحة بس، فكان هيفضل يقول "محدش استلمها" بعد ما الموظف استلمها.
  - **لوحة الرحلات بترتب العربية اللي فيها مشكلة فوق**، مش بالميعاد: استغاثة مفتوحة ← طوارئ ← خارج المسار ← GPS ساكت ← الباقي. لوحة بالميعاد بس بتحط العربية الوحيدة المهمة في صفحة ٣ وقت الذروة. **وحالة `emergency` فاضلة على اللوحة** رغم إنها مش "ماشية" — بتفضل فيها لحد ما حد يقرر، فشيلها كان هيخفي أكتر رحلة محتاجة حد.
  - **"الـ GPS ساكت" بيتقاس من آخر نقطة، ولو مفيش — من لحظة الحركة.** رحلة اتحركت من ١٠ دقايق ومبعتتش ولا نقطة هي أسكت واحدة مش أقلهم. ومش على `preparing` (لسه محدش طلب منها مواقع). الحد في `platform_settings` (`trip.gps_silence_alert_seconds` = ١٢٠، معيار #11). القاعدة مكتوبة مرتين (SQL للفلتر وPHP للشارة) **واختبار بيقارنهم على نفس الصفوف**.
  - **🔒 اللوحة عن العربية مش عن الناس:** أسماء الركاب الأولى بس، مفيش تليفونات ولا نقاط التقاء ولا المسار المسجّل. وزرار `Call` اللي في الـ prototype **مش موجود بقصد** — مكالمة من الموظف محتاجة رقم مقنّع، وشاشة فيها كل عربيات المدينة بأرقام أصحابها هي النسخة الأولى الغلط من الفيتشر ده.

  - **🔴 data migration بتعيد كتابة صلاحيات الأدوار** (`2026_10_05_090000_sync_admin_role_permissions`). الصلاحيات صفوف متخزنة (Spatie) ومابتتكتبش غير مع `admin:create` أو الـ seeder — فعلى staging اللي شغال بالفعل، `trip.view` **ماكانتش هتوصل لحد، ولا حتى super_admin**، واللوحة كانت هترفض الكل من غير ولا سطر في اللوجات. الـ migrations هي الخطوة الوحيدة اللي كل نشر بيعملها. **أي صلاحية جديدة بعد كده محتاجة migration زيها.**

  **باجين حقيقيين اتكشفوا:**
  1. 🔴 **أي دور غير التوثيق كان بياخد 403 أول ما يدخل** — الدخول كان بيروح لطابور التوثيق دايمًا، والـ safety lead مامعهوش `verification.view`. يعني **مكتب الاستغاثات كانت أول شاشة يشوفها بعد MFA ناجح هي رفض**. بقى فيه `/admin` بيوجّه كل دور لأول صفحة يقدر يفتحها (الأمان ← الرحلات ← التوثيق ← السائقين)، والمالية — اللي لسه مالهاش صفحة — بتاخد رسالة صريحة.
  2. 🟠 **`/admin` من غير مسار بعده كان بيرجّع JSON 401 لزائر مش مسجّل** مش تحويل للدخول: `redirectGuestsTo` كان بيطابق `admin/*` بس.

  **واتصلّح في commit لوحده قبل الشريحة:** الـ suite كان **1,372 من 1,374** على الفرع، مش كله أخضر. الاتنين مش باج في الكود: (أ) سطر الـ changelog اللي اتضاف مع حارس `nextStep` كتب القيمة الغلط بين backticks، والحارس عمل شغله على الجملة اللي بتعلن عنه · (ب) اختبار `live_booking_key` كان بيطابق `'pending'` حرفيًا، وMySQL 8 — **اللي الإنتاج شغال عليه** — بيرجّعها `_utf8mb4\'pending\'`. يعني الاختبار كان شغال على بيئة التطوير بس.

  **ملاحظة بيئة:** MariaDB ‏10.5+ بيرفض migration الـ `vehicles` (عمود generated مفهرس على `CHAR` — `ulid` بيتعمل CHAR) — ده قيد في MariaDB الجديد، والإنتاج MySQL 8 فمش متأثر. الاختبارات هنا اتشغلت على **MySQL 8.0** في Docker، يعني نفس محرك الإنتاج لأول مرة. لو حد هيطوّر محليًا على MariaDB أحدث من 10.4 هيقابل ده.

  **الناقص من Phase 13:** المؤشرات (DASHBOARD) · **الأعضاء: الإيقاف برقم قضية ومهلة ٢٤ ساعة** (ده كمان اللي يخلّي "Freeze driver account" اللي في الـ prototype ممكن) · escort mode · سجل التدقيق · الإعدادات · المدفوعات (مستنية Phase 8) · الكوريدورات. **وفتح ملفات الأدلة من الداشبورد** — العدد ظاهر، الفتح محتاج رابط موقّع وصلاحية زي `verification.view_document`.

- **2026-10-02** — **Phase 10 — الشريحة التانية: المراجعات العامة والإبلاغ وفلتر `minRating`.** 3 endpoint + فلتر صارم + 35 اختبار.

  **القرار الكبير هنا، والمصادر ساكتة عنه تمامًا: المراجعة مفيهاش اسم اللي كتبها ولا تاريخ بالظبط — الشهر بس.**

  الرحلة فيها من واحد لتلاتة. يعني مراجعة بتاريخ بيوم **بتحدّد الرحلة**، والرحلة **بتحدّد الشخص** — فالتاريخ بيسمّي اللي كتب المراجعة حتى لو الرد مافيهوش اسم. وده أخطر هنا من أي سوق عادي لسبب واحد محدد: **السائقة معاها نقطة التقاء الراكبة، يعني عارفة باب بيتها**. راكبة بتكتب بصراحة عن سائقة تقدر تلاقي بيتها، وتقدر تتعرف عليها من التاريخ، معرّضة بشكل مفيش مشتري مجهول على الإنترنت معرّض له — **والنتيجة مش مراجعات أعدل، دي مراجعات أهدى**. والقارئ مش بيخسر حاجة تقريبًا: "الشهر" هو اللي البروفايل بيوصّله فعلًا.
  **ومجهولة لصاحب البروفايل كمان**، وده مقصود مش سهو: إنك تعرف مين دّاك نجمتين **هي** وسيلة الانتقام، مش مجاملة. ومفيش `bookingId` في الرد كمان، لأنه كان بيخلّي صاحب البروفايل يفتح الرحلة ويقرا اسم اللي كتب من قايمة ركابها.

  **قرارات تانية:**
  - **الـ endpoint مربوطة بالـ COMMUTE مش بـ user id.** ومفيش payload واحد في الـ API بيرجّع معرّف مستخدم (`PersonSummary` فيه اسم أول عام ومفيش حاجة قابلة للحل) — فـ`/users/{id}/reviews` كانت هتضطرنا نبدأ نوزّع ids، يعني **نقض قرار من Phase 6 عشان شاشة واحدة**. الكلاينت معاه الـ commute id من البحث أصلًا.
  - **الإبلاغ بيعلّم ومابيشيلش.** `flagged` صف في طابور مش حكم: المراجعة تفضل على البروفايل **وفي المتوسط** لحد ما موظف يقرر. العكس كان هيخلّي "أبلغ عن كل مراجعة تحت ٤ نجوم" طريقة ميكانيكية لتبييض السجل — واللي أكتر الناس حمسًا لكده هم بالظبط اللي نظام التقييم موجود عشان يبيّنهم. `hidden` (قرار موظف) هو الوحيد اللي بيشيل.
  - **الإبلاغ للطرف اللي المراجعة عنه بس** — مش اللي كتبها (هو كتبها) ومش غريب (ده تسخير طابور بشري ضد حد)، و**مش على مراجعة لسه مخفية** (حد ماشافهاش، فإبلاغ عنها معناه إنه اتبلّغ بيها من حد). التلاتة **404** عشان مايتفرّقوش عن id غلط.
  - **`minRating` فلتر صارم** (قاعدة الـ Bible: "hard conflicts never receive a soft score") — بس **سائقة محدش قيّمها بتفضل ظاهرة**. `null` معناها "مفيش تقييم" مش صفر، وإخفاء السائقات الجديدات = بداية باردة بتجوّع المنصة من العرض + جواب غير حقيقي، لأن محدش قال عنها حاجة وحشة.

  **وباج في أول كتابة للفلتر، اتكشف وأنا بكتبه:** استخدمت `whereHas` على صف `user_stats` — وده **بيستبعد السائقة اللي مالهاش صف أصلًا**، وهي كل سائقة ماكملتش رحلة (الصف بيتكتب لما رحلة تكمل). يعني الفلتر كان هيعمل بالظبط العكس من اللي كاتبه عشانه. اتعاد كتابته بصيغة النفي — **"مفيش دليل إنها تحت الحد بتاعك"** — وفيه اختبارين على الحالتين (صف برقم `null`، ومفيش صف خالص).

  **وفخ تكرر للمرة التالتة:** `UserStat` مالهاش `$fillable` بقرار (بيتكتب بـ jobs بس)، فـ`updateOrCreate` بترمي "Add [user_id] to fillable". ده وقع في تجميعة الصفحة الرئيسية، وفي `CompleteTripAction`، ودلوقتي في اختبار. **اتعمل helper واحد** (`setUserStat`) في `Pest.php` بيكتب بالـ query builder والسبب مكتوب فيه، فالفخ ماينفعش يتكرر في اختبار تاني.

  **الناقص من Phase 10:** **درجة الثقة** بس — ومحتاجة قرارك. المصادر بتحدّد الأعمدة بس (`score` 0–100 **داخلي ومابيتعرضش للمستخدم**، `public_tier` = `new`/`trusted`/`highly_trusted`، و`components` json) و**مفيش معادلة ولا أوزان ولا حدود مستويات في أي مستند من التلاتة**.

- **2026-10-02** — **Phase 10 (التقييمات) — الشريحة الأولى: التقييم المزدوج الأعمى.** 4 endpoint + أمر مجدول + 28 اختبار.

  فخ #26 بيسمّي الفشل بالنص: "لو الـ API رجّع التقييم قبل ما الطرفين يقيّموا، الحماية اتكسرت حتى لو الشاشة مبتعرضهوش". فمعظم الشغل هنا عن **اللي الـ API بيرفض يقوله**، وتلات مسارات كانت هتهزم التصميم من غير ما تقرا ولا صف مخفي واحد — كل واحد منهم اتقفل بقرار واضح:

  1. **نافذة التقييم بتتقفل مع لحظة الكشف.** رقم واحد مش اتنين. الـ Bible بيقول التقييم يبان لما الاتنين يقيّموا "**أو** تعدّي ٧ أيام" — ولو التسليم عاش بعد النافذة دي، حد يقدر يستنى اليوم السابع، يقرا اللي هي كتبته عنه، وبعدين يردّ عليه. ده double-blind بيُهزَم **من الباب الأمامي** مش بيتكسر.
  2. **التعديل بيترفض أول ما التقييم يبقى مرئي**، مهما قالت ساعة التعديل. نافذة التعديل موجودة عشان تصلّح خطأ كتابة في الدقيقة اللي بعد الكتابة وخلاص. من غير القاعدة دي، "قيّم ٥ نجوم → استنى الكشف → اقرا بتاعها → عدّل لـ١" بيبقى **نداءين API عاديين تمامًا**.
  3. **🔴 المتوسط — وده أخفى واحد، والسبب اللي خلّى الحساب يشتغل على الكشف مش على التسليم.** تصفية استعلام التقييمات هي النص الواضح. النص اللي بيتسرّب هو **الحساب**: سائقة قاعدة على ٥.٠٠ من ٤ رحلات وبتشوف ٤.٦٠ تظهر، عرفت **بالنجمة** اللي الراكبة قالته عنها — وعرفته قبل ما تكتب بتاعها. تصفية الاستعلام مالهاش قيمة لو المتوسط بيسرّب من حواليها.

  **قرارات تانية:**
  - **`direction` و`reviewed_user_id` بيتقروا من الحجز، عمرهم ما بيتقبلوا من الطلب** — نفس قاعدة `reported_user_id` في البلاغ ولنفس السبب: حقل بيسمّي اللي التقييم عنه هو طريقة تحطّ نجوم (أو تعليق) على حد غريب.
  - **`visible_at` له كاتب واحد** (`RevealRatingsAction`) بنفس منطق `SafetyEventLog`: العمود ده **هو** الحماية، ومكان تاني بيملاه هو مكان تاني يقدر يملاه بدري. والكشف **في أزواج وبنفس الـ timestamp** — كشف واحد قبل التاني ولو بطول request بيسيب نافذة حد يقرا فيها بتاع التاني وبتاعه لسه مخفي.
  - **أمر مجدول كل ساعة** (`ratings:reveal-due`) هو النص اللي بيخلّي الفيتشر يشتغل أصلًا: لو الكشف محتاج الطرفين، راكبة مابتقيّمش عمرها بتخلّي تقييم سائقتها مخفي للأبد — و**أهدى طريقة تمنع مراجعة سيئة تبقى إنك ماتكتبش واحدة**. كل ساعة مش كل يوم، لأن تمرير يومي بيخلّي الكشف يتأخر لحد ٢٤ ساعة — مدة كفاية إن حد بيراقب **توقيت** الظهور يستنتج منه، وده نسخة أضعف من نفس التسريب.
  - **البلاغ المقفول/الرحلة الملغية مش قابلين للتقييم** — "احجز وبعدين ألغي" ماينفعش يبقى طريقة تحطّ نجوم على حد ماركبتش معاه.
  - **النافذة بتتقاس من يوم الرحلة مش من صف الحجز.** الحجز بيتعمل لما المقعد يتوافق عليه، وده ينفع يبقى شهر قبل الرحلة — القياس من هناك كان بيقفل النافذة قبل الرحلة ما تحصل.

  **الجانب المجاني:** `PersonSummary` بيقرا `avg_rating_as_driver` / `avg_rating_as_passenger` من Phase 6 وبيرجّع `null` لعدم وجود تقييمات. البحث وتفاصيل المطابقة وأعضاء المجموعة ومراجعة طلبات السائقة **كلهم بقوا بيحملوا أرقام** من غير أي تغيير في الكود بتاعهم.

  **ولاقيت نقص في `DEPLOYMENT.md`:** جدول الأوامر المجدولة كان فيه **٢ من ٤** بس — `trips:flush-locations` و`trips:purge-locations` ماكانوش مذكورين، والتاني هو اللي بيحقّق وعد الاحتفاظ بـ٩٠ يوم. الجدول بقى كامل بالخمسة وكل واحد مكتوب جنبه "لو ما اشتغلش إيه بيحصل" — جدول ناقص في ملف تشغيل هو بالظبط نوع الحاجة اللي بتتنسى.

  **الناقص من Phase 10 (الشريحة التانية):** قايمة مراجعات الآخرين على البروفايل · الإبلاغ عن مراجعة + الـ moderation · **درجة الثقة** — ودي محتاجة قرارك: المصادر بتحدّد الأعمدة بس (`score` 0–100 **داخلي ومابيتعرضش**، `public_tier` = `new`/`trusted`/`highly_trusted`، و`components` json) و**مفيش معادلة ولا أوزان ولا حدود للمستويات في أي مستند من التلاتة**. هحسب `components` من حقايق موجودة فعلًا وأحطّ الأوزان والحدود في `platform_settings` بقيم افتراضية موثّقة (معيار #11) وأرفعها لك كقرار — مش كأنها مواصفة.

- **2026-10-02** — **✅ Phase 11 (الأمان) خلصت — والحاجتين الفاضلين مش بتاعتها.**

  اللي اتعمل في المرحلة: SOS والتنبيه الصامت · جهات الطوارئ · البلاغات · الحظر باتجاهين · **مشاركة الرحلة المباشرة** · **رفع الأدلة**. اللي كان مكتوب إنه فاضل، وطلع بعد قراية المصادر إنه **مش Phase 11**:

  | البند | كان مكتوب | الصح | ليه |
  |---|---|---|---|
  | Night escort mode | Phase 11 | **Phase 13** | تحكّم أدمن على كوريدور (`armed_by` → `admin_users`)، مراقبة من فريق العمليات، زرار في nav الداشبورد. مفيش endpoint جاي (D4) |
  | `auto_share_trips` | ضمنيًا "شغّال" | **Phase 12** | الرابط لازم يتسلّم لحظة إنشائه (التوكن بيرجع مرة واحدة)، فمحتاج قناة تسليم |
  | رقم القضية (شاشة 35) | Phase 11 | **Phase 13** | **مفيش حاجة في المنصة بتوقف حساب أصلًا** — دوّرت: `account_status` مابيتحوّل لـ`suspended` إلا في الاختبارات بالقوة. الإيقاف فعل أدمن، وهو نفسه المكان اللي رقم القضية ومهلة الـ24 ساعة بيتكتبوا فيه |

  **تلات بنود كانوا مكتوبين في المرحلة الغلط، وكلهم في نفس الاتجاه** (حاجة بتحتاج الأدمن أو الإشعارات مكتوبة على الأمان). ده نفس الانحراف اللي اتصلّح في أرقام المراحل 2026-09-26، بس على مستوى البنود مش الأرقام — وكل واحد منهم **لو اتعمل دلوقتي كان هيكتب كود محدش بيقراه**.

- **2026-10-02** — **🔒 قنبلة فك ضغط (decompression bomb) في مسار الصور — ثغرة حقيقية في كود كان موجود، اتكشفت بالغلط.**

  اختبارات الأدلة الجديدة نجحت لوحدها وفشلت مع الـ suite كله بـ `Allowed memory size exhausted` جوّه `ImageSanitiser`. الرسالة بتشاور على السانيتايزر وكأنه هو الباج — وهو مش هو. بس التفتيش طلّع اللي أهم:

  **`ImageSanitiser::sanitise()` كان بينادي `imagecreatefromstring()` على طول من غير ما يبصّ على الأبعاد.** وصورة مضغوطة **مابتقولش حاجة** عن تكلفة فتحها: ٢٠٠ كيلوبايت JPEG ينفع تعلن ٢٠٠٠٠ × ١٥٠٠٠ بكسل، وGD بياخد ٤ بايت لكل بكسل = **١.٢ جيجابايت** قبل ما حد يتكلّم. و**حد حجم الملف في الـ FormRequest مابيمنعهاش** — الملف فعلًا صغير، البيتماب هو اللي مش صغير. يعني أي **حساب مسجّل دخول بس** يقدر يوقّع الـ worker من تلات endpoints (توثيق الهوية · مستندات العربية · أدلة البلاغ).

  **الإصلاح:** `getimagesizefromstring()` بتقرا الهيدر بس (ببلاش) **قبل** أي فك ضغط، والأبعاد بتترفض فوق السقف بـ `DOCUMENT_DIMENSIONS_TOO_LARGE` (422، مش 413 — البايتات تمام، الصورة هي اللي بكسل كتير) والسقف في `error.fields` عشان الكلاينت يقدر يقوله. السقف **١٦ ميجابكسل** في الكونفيج: بيغطّي كل كاميرات الموبايل الشائعة (١٢ عادي) وبيحدّ البيتماب عند ~64MB اللي بيدخل في عملية 128MB.

  **تلات حاجات تانية طلعت من نفس الخيط:**
  1. **`thrownErrorCodes()` كان بيفحص `Actions/` و`Controllers/` بس.** و`ImageSanitiser` و`DocumentIntake` الاتنين بيرموا — دول اللي بيرفضوا ملف مش مقروء وفحص فيروسات فاشل وصورة كبيرة — ومكانهم `Support/`، يعني **كود خطأ من Support كان يقدر يوصل لكلاينت من غير ما يدخل العقد خالص**. الفحص اتوسّع لـ`Support/` (واستثناء الأدمن اتوسّع معاه، قرار D4). الـ suite خضرا بعده، يعني مافيش أكواد تانية كانت ناقصة.
  2. **`memory_limit` للـ suite** بقى 512M في `phpunit.xml` بتعليق بيقول إن ده عن عملية الاختبار مش عن التطبيق: PHPUnit بيمسك نتيجة كل اختبار في عملية واحدة، فبعد ١٣٠٠ اختبار مش فاضل من الـ128M حاجة، وأي اختبار صور جديد بيكسر الرن ويشاور على مكان غلط.
  3. **`DEPLOYMENT.md`** بقى فيه قسم إعدادات PHP اللي الأمان متوقّف عليها (`memory_limit` ≥ 256M · `upload_max_filesize`/`post_max_size` ≥ 10M · `max_execution_time` ≥ 30) + شرح الفخ، لأن سقف الميجابكسل والـ`memory_limit` **لازم يتحركوا مع بعض**.

- **2026-10-02** — **🔴 تصحيحين في دليل الموبايل، الاتنين غلط كتبته أنا، والاتنين اتكشفوا لما قريت المصادر بدل ما أفترض.**

  1. **`auto_share_trips` علم أمان المنتج بيوعد بيه ومفيش كود بينفّذه.** الدايزين (شاشة 26) و`MASTER_PLAN` §167 بيقولوا "مشاركة تلقائية لكل رحلة"، والميجريشن مكتوب جنبه `// sees every trip automatically` — والعمود بيتخزّن وبيترجع في الـ API و**مفيش سطر واحد في المنصة بيقراه**. والدليل كان بيقول "On, this contact sees EVERY trip automatically... a contact with this enabled has a standing feed" — يعني كنت بوصّف فيتشر مش موجود، واللي بتشغّله بتفتكر إن أختها هتشوف كل رحلة.
     **وليه ماينفعش يتعمل دلوقتي، وده الجزء المهم:** الرابط التلقائي **لازم يتسلّم في نفس لحظة إنشائه**، لأن التوكن بيترجع مرة واحدة والمخزّن هاش بس. فإنشاء المشاركة دلوقتي وتسليمها بعدين **مش خيار** — ده بيكتب روابط محدش على وجه الأرض يقدر يفتحها. الفيتشر محتاج قناة تسليم = **Phase 12**. العمود بيفضل بيتخزّن عشان نيّة الشخص ماتضيعش، والدليل بقى بيقول الحقيقة ويقول للموبايل مايكتبش نص بصيغة المضارع. **وفيه سؤال مفتوح للمستخدم** (القسم 8.0 في الخريطة): نسيب السويتش ظاهر بنص مستقبلي ولا نخفيه؟
  2. **Night escort mode مش فيتشر موبايل أصلًا.** كنت كاتب في الدليل إنه "نافذة جهة اتصال موثوقة بتتابع فيها" — وده اختراع مني. المصادر بتقول: `escort_windows` فيه `corridor_id` و`armed_by` → **`admin_users`** و`is_auto`، و`MASTER_PLAN` §170 "بيتفعّل تلقائيًا ٩م–٥ص **مع مراقبة من فريق العمليات**"، و§322 بيحطّه **في nav الداشبورد**، و§341 toggle في Settings. يعني **تحكّم أدمن على كوريدور، ومش هيبقى له endpoint** (D4) — مكانه **Phase 13 مش 11**.
     **وماتعملش دلوقتي بقرار**، مش نسيان: مفيش حاجة تقرا حالة التسليح لحد ما الداشبورد يوجد، وأمر مجدول بيكتب صفوف محدش بيقراها مش فيتشر. **واتسجّل تعارضين في السكيمة** لازم يتحلّوا وقتها (القسم 8.0.1 في الخريطة): `safety_events.user_id` مطلوب والـ Bible حاطط `escort_armed` كنوع فيه (وتسليح نافذة مش حدث شخص)، و`corridors.status` بتخلط `escort_armed` مع حالات الصحة فكوريدور ينفع يكون `driver_short` ومُسلَّح في نفس الوقت والعمود مابيسعش الاتنين.

- **2026-10-02** — **Phase 11 — رفع الأدلة على البلاغ.** 2 endpoint + 22 اختبار.

  1. **الملف بيمشي في نفس الـ `DocumentIntake`** اللي بطاقات الهوية بتمشي فيه، وبنفس الترتيب: **افحص البايتات الأصلية** → **أعِد الترميز** (ده اللي بيشيل الميتاداتا فعلًا) → **وبعد كده بس اكتب على الديسك الخاص**. مسار رفع تاني كان هيبقى مكان تاني يقدر يفقد خطوة بهدوء، وده المسار الوحيد اللي اللي بيرفع فيه غالبًا غريب عننا تمامًا — البلاغ ينفع يتبعت من حساب ماعملش غير إنه سجّل دخول.
  2. **إعادة الترميز هنا أهم من أي مكان تاني في المنتج، مش أقل.** صورة متصوّرة في مكان الحادثة شايلة في الـ EXIF إحداثيات **المكان اللي الشخص كان واقف فيه وهو خايف** — والبلاغ بيقراه موظفين وممكن يسافر أبعد من كده. هي صوّرت عربية، ماوافقتش تسلّم موقعها. فخ #24، وده أحد أمثلته.
  3. **صور بس** (`photo` / `screenshot`). الـ `EvidenceKind` فيه `video` و`audio` و`document` والسكيمة فيها مكانهم من Phase 1 — بس تنضيف الميتاداتا بيتعمل بإعادة ترميز صورة نقطية، ومفيش مكافئ لحاوية فيديو أو صوت. قبول واحد منهم معناه **يا تخزين غير منضَّف** (وتسليم الـ GPS ومعرّفات الجهاز اللي جوّاه) **يا ادّعاء حماية مش موجودة**. الرفض بصراحة أأمن من الاتنين، والسبب مكتوب لفريق الموبايل بالنص.
  4. **مفيش path ولا URL ولا hash بيرجع في أي رد** (فخ #23). اللي رفع عارف هو رفع إيه — هو اختاره قبل ثواني — والمراجع بيقراه من الداشبورد اللي بيصادق على جدول مستخدمين تاني خالص. النتيجة اللي لازم الموبايل يصمّم عليها: **الكلاينت مايقدرش يعرض thumbnail** لللي اتضاف، فيحتفظ بنسخة محليّة لو الشاشة محتاجة.
  5. **مفيش حاجة تتشال بعد ما تتضاف** — `incident_evidence` سلسلة حفظ ومابيتمسحش، والموديل بيرفض الحذف أصلًا. ده مكتوب كاختبار مش كتعليق، لأن كلاينت بيعرض زرار "شيل" مش قادر ينفّذه أسوأ من كلاينت بيأكّد قبل الرفع.
  6. **سقف ٥ ملفات للبلاغ**، لأن الجدول مابيتمسحش: أي حاجة تتكتب فيه بتتكتب لمدة الاحتفاظ كلها، فمسار رفع غير محدود = التزام غير محدود. والسقف بيرفض **الملف السادس**، عمره ما يرفض البلاغ.
  7. **البلاغ المقفول بيرفض الإضافة** (`INCIDENT_CLOSED`, 409) — ملف بينزل على حالة مقفولة ملف محدش هيقراه، والرد عليه بـ"اتقبل" أسوأ من الرفض لأن الشخص بيفتكر إن حد معاه. الرفض بيوجّهه يبعت بلاغ جديد، وده اللي بيحطّ بني آدم قصاده تاني. و**حالة البلاغ نفسها مش بترجع في الخطأ**.
  8. **مفيش `safety_event` لكل ملف.** إنشاء البلاغ نفسه مكتوب خلاص في السجل اللي مابيتمسحش، وصف زيادة لكل صورة بيزوّد حجم جدول المشغّلين بيقروه من غير ما يزوّد معلومة — صف الدليل **هو** السجل إن ملف وصل، وهو نفسه مش قابل للمسح.

  **واتكشف فخ قديم في نفس الشغل:** `LIVE_SHARE_ALREADY_ENDED` كان له status من غير ترجمة، و`__('errors.X')` بترجّع المفتاح نفسه لما ماتلاقيش سطر — يعني الـ API كانت بترد على بني آدم بالنص `errors.LIVE_SHARE_ALREADY_ENDED` ومحدش فشل، لأن الترجمة الناقصة مش خطأ في Laravel. وده أسوأ شكل للباج في الملف ده بالتحديد: `message` هو اللي الكلاينت بيعرضه لما مايكونش عنده حالة للـ `code` — وهي بالظبط حالة أي **code جديد**، فأول واحد يشوف خطأ جديد هو الأكثر احتمالًا إنه يتعرض له باسم تقني. ودي أكواد الأمان. **اتضاف اختبار** (`ConventionsTest`) بيتأكد إن كل كود له نص حقيقي بالعربي والإنجليزي، واتأكدت إنه مش اختبار فاضي.

- **2026-10-02** — **Phase 11 — Share Live Trip: الرابط المؤقت اللي حد موثوق بيفتحه.** 3 endpoint مصادَق عليها + **صفحة واحدة بدون مصادقة خالص** (`GET /s/{token}`، على راوتر الويب مش `/v1`) + 31 اختبار.

  الـ feature كله عبارة عن URL بيعدّي المصادقة، فكل قرار فيه عن **تحديده** مش عن تشغيله:

  1. **الـ token هو الصلاحية كلها**، فهو 43 حرف من `random_bytes` و**متخزّن هاش بس** (فخ #29): تسريب الداتابيز مايطلّعش ولا رابط شغّال، و id متسلسل كان هيخلّي أي حد يعدّد رحلات الناس. والنص الصريح **بيترجع مرة واحدة** وقت الإنشاء وخلاص — ولا لصاحبه. قراية تانية للمشاركة بتديك `viewCount` مش الرابط، لأن access token مسروق كان هيحصد كل رابط الشخص عمله.
  2. **الرابط بيموت مع الرحلة.** `expires_at` = نهاية الجلسة + سماح قصير، وسقف أقصى (180د) للجلسة اللي السائقة ما قفلتهاش — رابط بيعيش بعد رحلته هو **شباك دائم على أي حاجة الشخص ده بيروحها بعد كده**. ومفيش `expiresAt` في الـ request: المدة سياسة مش قرار كلاينت.
  3. **صفحة واحدة للمنتهي والملغي واللي عمره ما كان موجود.** التفريق بينهم بيأكّد إن token متخمّن كان حقيقي مرة — وده بيحوّل 404 لـ oracle على رحلات الناس. نفس الـ status ونفس البايت بالظبط، ومختبَر كده.
  4. **اللي الصفحة بتعرضه ضيّق بقرار.** الاسم الأول العام · العربية (باللوحة) · الموقع الحالي · الوجهة والميعاد. **مش بتعرض:** أي رقم تليفون ولا اسم كامل ولا عنوان · **ولا بقية الركّاب** · ولا تاريخ الـ GPS · ولا أي id. السبب اللي بيضيع بسهولة: **اللي بيفتح الصفحة غريب عن السائقة** — هي ماوافقتش تشارك أي حاجة مع الشخص ده، والراكب ماينفعش يوافق بدالها. فالصفحة بتشيل اللي حد محتاجه يتصرّف في طارئ، ومفيش حاجة تفضل مفيدة له بكرة.
     اللوحة **موجودة**، وده الحكم الوحيد اللي محتاج يتقال: هي بتعرّف عربية السائقة لحد مالهوش علاقة بيها، وده تكلفة حقيقية. موجودة لأن من غيرها الـ feature مابيعملش شغله — حد مش قادر يقول العربية إيه مامعاهوش حاجة يديها لحد.
  5. **الصفحة asset-free بالكامل** — مفيش `@vite` ولا خط خارجي ولا map tiles. كل request خارجي من الصفحة بيبعت الـ referrer، والـ referrer هو الـ URL، والـ URL **هو** الصلاحية. `Referrer-Policy: no-referrer` بيغطّيها، بس صفحة مابتعملش أي request لطرف تالت **مايقدرش** يتسرّب منها الـ token مهما الهيدر اتعامل معاه إزاي بعدين.
  6. **`no-store` + `noindex`** مش تزويق: كاش ماسك الصفحة = رابط عايش بعد انتهاء صلاحيته، وده الخاصية الوحيدة اللي التصميم كله قايم عليها. ورابط متفورورد وصل لـ index بحث = مشاركة خاصة بقت منشورة للأبد.
  7. **`view_count` مش analytics.** اللي شارك الرابط لأنه مرتاح مش قوي، سؤاله لما يفتح الشاشة هو "هو بص ولا لأ" — فالعدّاد بيتحرك على كل عرض لرابط **شغّال** بس (رابط ميّت مابيتعدّش، وإلا الشاشة كانت هتقول إن حد شاف حاجة وهو ماشافش).

  **ملاحظتين من الاختبارات:** `view_count` كان بيترجع `null` في رد الإنشاء لأن الصفر جاي من default العمود واللي الموديل مابيعرفوهوش — بقى بيتحدد صراحةً. و`contactId` مش موجود بقى **404** مش مشاركة بتتعمل بهدوء من غير جهة.

  **الناقص من الفصل 10:** رفع الأدلة على البلاغ و escort mode.

- **2026-09-29** — **Phase 11 (الأمان) — الشريحة الحرجة: SOS وجهات الطوارئ والبلاغات والحظر.** 12 endpoint + 41 اختبار. **كلهم في طبقة "مسجّل الدخول" بس — مفيش بوابة توثيق ولا بروفايل كامل**، وده أهم قرار في الشريحة: حد في مشكلة على جنب الطريق مش هيقعد يكمّل رفع بطاقة، و403 في اللحظة دي أسوأ رد المنصة تقدر تديه. وفيه اختبارات موجودة **بس عشان تثبت إن البوابة مش موجودة**.

  **القرارات:**
  1. **الـ SOS بيتسجّل قبل ما العداد يخلص.** العداد على الموبايل وبيحمي من الضغط بالغلط — مش بوابة للتسجيل. لو الموبايل اتاخد أو البطارية خلصت في العشر ثواني، تصميم بيستنى التأكيد ماكانش هيسيب أثر إن حاجة حصلت أصلًا. إنذار كاذب بيتلغي بعد لحظة = صف واحد وسطر في الداشبورد؛ العكس = حد حصلّه حاجة ومحدش سمع.
  2. **الإلغاء مابيمسحش.** نمط ضغطات بتتلغي بعد ثواني، نفس المسار ونفس السائق، هو بالظبط الإشارة اللي فريق الأمان محتاجها — وبتبقى مش موجودة لو كل واحدة بتمسح نفسها.
  3. **الخطورة بتتحدد من التصنيف مش من الطلب.** اللي لسه متعرّض لمضايقة ماينفعش يتسأل يقيّم حالته بين "متوسط" و"عالي"، وأي اختيار هيبقى غلط: يقلّلها فالبلاغ يستنى ورا شنطة مفقودة، أو يكبّرها فالحقل يفقد معناه. وكلاينت يقدر يحددها = كلاينت بيملك ترتيب طابور الأمان.
  4. **الحظر في الاتجاهين** (الفلتر موجود من Phase 6، ده الصف اللي بيغذّيه)، **ومفيش حاجة تقول للمحظور**، والقائمة اتجاه واحد. واللي بتحظر **مابيتكتبلهاش safety_event**: الجدول ده بيقراه المشغّلين، وصف بيقول "هي حظرته" في جدول الموظفين بيبصّوا فيه بيحوّل فعل حماية خاص لحاجة قابلة للمناقشة.
  5. **جهات الطوارئ أخطر feature صغير في المنتج**، والخطر بالعكس من اللي باين: القائمة دي مش "مين أكلّم" — دي **مين بيستقبل موقع الشخص**. شريك مسيء بيحطّ نفسه فيها بـ `auto_share_trips` عنده بثّ شكله قانوني لكل صبح هي بتروح فيه فين. فالقائمة **محدودة بـ5**، والمسح **فوري ومن غير أي تأكيد** (حد بيمسح جهة ممكن يكون بيعملها بسرعة وفي الخفاء، وكل خطوة زيادة خطوة بتتعمل وهو ممكن يكون متراقب)، وتغيير الرقم **بيلغي التأكيد** لأن شارة "مؤكَّد" على رقم محدش وصله هي اللي كانت هتمنع أي حد يبص تاني.
  6. **`SafetyEventLog` بيشيل المفاتيح الحساسة** من `metadata` بالكود مش بالاتفاق — الجدول ده ماينفعش يتمسح، فأي حاجة حساسة تتحط فيه بتبقى فيه للأبد، والضغط إن "نضيف حقل مفيد واحد كمان" في عمود JSON بيمشي في اتجاه واحد بس.

  **الناقص من الفصل 10 (وقتها):** Share Live Trip (اتعمل 2026-10-02، فوق) ورفع الأدلة على البلاغ و escort mode.
- **2026-09-29** — **Phase 9 — كشف الخروج عن المسار.** مفيش endpoint جديد: `deviation_detected_at` و`deviation_distance_meters` بيتحسبوا على كل موقع جديد وبيترجعوا في `GET /trips/{trip}` (شاشة 39). و`distanceFromRoute` اتضافت للـ `GeoQueryEngine` (معيار #7 — مفيش حساب جغرافي بره دومين Geo). **القياس لخط المسار مش لنقاطه:** polyline من مزوّد فيه نقطة كل بضع مئات متر، فقياس لأقرب نقطة كان هيقول إن عربية ماشية في نص الطريق بالظبط بره بمئات الأمتار — وده الفرق بين تنبيه حد بيتصرف عليه وتنبيه بيتعلّم يتجاهله. وكل segment بيُحسب على مستوي محلي مش على الكرة: على طول بضع مئات أمتار الانحناء أقل بكتير من خطأ الموبايل نفسه، والنسخة المسطّحة ضربات معدودة مكان كذا استدعاء trigonometry — وده بيفرق لأنها بتشتغل على كل ping من كل رحلة حيّة. **وأهم قرار: الفحص وقت `in_progress` بس.** وهي بتلم الناس، الخروج عن الخط المباشر **هو الشغل** — سائقة بتعدّي على نقطة التقاء مخصّصة اتوافق عليها بعد النشر بتعمل بالظبط اللي اتفقت عليه، وتنبيه عليها معناه إن التنبيه هيولع أكتر ما يكون على أكثر السائقات تعاونًا. والوقت الأول بيتحفظ وماينكتبش فوقه، والمسافة بتحفظ **الأسوأ**: يعني إمتاح بدأ وقد إيه وصل. التنبيه للـ ops نفسه Phase 12/13 و`safety_events` Phase 11 — اللي موجود دلوقتي هو **الدليل** اللي التلاتة دول هيقروه، وهو الجزء اللي ماينفعش يتعمل بأثر رجعي.
- **2026-09-28** — **عقد التسليم لفريق الموبايل: `RAFEEQ_MOBILE_API_GUIDE.md`** (بطلب المستخدم). إنجليزي بملخص عربي: كل شاشة من الـ٤٧ بـ endpoints بتاعتها وحالتها · فهرس كامل بالـ92 endpoint · شرح كل حقل ترجع ومعناه وإمتاح بيبقى `null` · الأشكال المشتركة (`person`، الحجز، الرحلة، السشن) مشروحة مرة واحدة · القواعد اللي مش باينة في أي schema (الفلوس قروش · الأيام bitmask · التوكن مرة واحدة · الخصوصية مبنية في الـ API مش في الشاشة) · ترتيب مقترح للبناء · واللي مش جاهز بمرحلته · والقرارات المفتوحة اللي تقدر تغيّر العقد. و`MobileApiGuideTest` (52 اختبار) بيمنعه يتعفّن **في الاتجاهين**: مفيش endpoint مذكور وهو مش موجود، ومفيش endpoint شغّال وهو مش مذكور — والتاني ده الأهم، لأن endpoint عملناه وما اتوثّقش هو شغل الفريق مش شايفه، وده أصلًا سبب وجود الملف. **الاختبار لقط ١٠ endpoints كنت كاتبهم بأسماء parameters مختصرة (`{c}` مكان `{commute}`) ومش موجودين بالشكل ده** — يعني كان هيكتب كلاينت على مسار مش موجود.
- **2026-09-26** — **Phase 9 — عدّاد الانتظار.** 3 endpoints (`GET`/`POST /v1/trips/{trip}/wait-timers` · `.../extend`) + 25 اختبار. **مفيش endpoint بيوقف العدّاد بنيّة:** `She's here` هو الـ check-in و`Mark no-show & depart` هو الـ no-show، والاتنين بيقفلوه في نفس النداء — لأن endpoint منفصل معناه السجلّين يقدروا يتعارضوا، والتعارض بيقع دايمًا في نفس الاتجاه: عدّاد سايب شغّال على راكبة اتسجّلت حاضرة بيتقرا بعد شهور كإنها اتسيبت عند البوابة. و`late` بقى له مصدر أخيرًا: العربية استنّتها = `late`. وأهم تفصيلة: **`no_show` و`driver_left` قيمتين مختلفتين** — السائقة من حقها تمشي في أي وقت، بس إنها تمشي بعد تسعين ثانية من مهلة خمس دقايق حكاية تانية خالص عن إنها مشيت بعد ما المهلة خلصت، والراكبة اللي اتسجّلت غايبة من حقها إن الفرق ده يتسجّل مش يتلمّ في قيمة واحدة. والنتيجة بتتحدد **بالساعة مش بكلام السائقة** — مفيش حقل في أي request بيحددها. والمهلة **بتتجمّد على الصف** وقت البداية، لأن نزاع عن صباح النهاردة لازم يُحسم على الوعد اللي كان ساري النهاردة مش على الرقم بعد ما الداشبورد تغيّره.
- **2026-09-26** — **Phase 9 — الحضور الفعلي وقرار D18 بضماناته.** 4 endpoints (`GET /v1/trips/{trip}/attendance` · `check-in` · `no-show` · `POST /v1/bookings/{booking}/dispute`) + state machine على `AttendanceStatus` + 28 اختبار (المجموع 1,098). **الاعتراض نزل في نفس الشريحة مع التأكيد مش بعده بمرحلة**، لأن D18 من غيره مش ضمانة ناقصة — هو **خصم مش متشكَّك فيه**. و`present`/`late`/`no_show` **نهائيين**: السائقة ماتقدرش ترجع في قرارها، وإلا راكب اتخصم منه الاتنين يتسجّل غايب الجمعة والنافذة ماتحميش حاجة. النافذة بتتحسب **من لحظة القرار مش من نهاية الرحلة** — لو من النهاية، سائقة بتسجّل غياب بعد يوم كانت هتدي الراكب نافذة مقفولة أصلًا. والـ GPS **دليل مساعد بدرجة ثقة (0–1) مش شرط**: تأكيد بيطلب إشارة كويسة بيفشل في جراج تحت الأرض، والسائقة هتتعلّم تسجّل الناس من الشارع عشان يشتغل. **باج لقطته الاختبارات:** `gps_corroborated` كان بيتحط `true` مجرد ما إحداثيات توصل — يعني سائقة بتسجّل حد من كيلومترين كانت بتاخد أقوى كلمة في الجدول على أضعف دليل فيه، وأي مراجع بيقرا العمود كان هيقراه بالمقلوب.
- **2026-09-26** — **Phase 9 (دورة حياة الرحلة) — العمود الفقري.** 4 endpoints (`GET /v1/trips/{trip}` · `start` · `status` · `complete`) + state machine على `TripSessionStatus` + 33 اختبار (المجموع 1,070). فحوص البداية كلها **بتتعاد لحظة القيام** مش موروثة من وقت النشر: رخصة انتهت الأسبوع اللي فات معناها الرحلة دي ماتحصلش. **أهم قرار: سكوت السائقة مش غياب** — صف حضور لسه `pending` وقت الإتمام يفضل `pending`، لأن D18 بيدي السائقة قرار فاتورة الراكب، وتحويل نسيانها لـ no-show كان هيمدّ السلطة دي لحاجة هي أصلاً ماعملتهاش. عمود جديد `trip_sessions.departed_at` (انحراف عن الـ ERD، موثّق): `started_at` هي لحظة فتح التطبيق مش لحظة تحرّك العربية، ومفيش مصدر أمين تاني لـ `on_time_rate` اللي تلات شاشات بيعرضوه لغريب بياخد قرار يركب مع حد.
- **2026-09-26** — **باج في الـ suite نفسه: الاختبارات كانت بتفشل كل يوم بعد ٩ مساءً.** الحجز بيقفل ٩ بالليل لليوم اللي بعده (`booking_deadline_hour`)، فحوالي مية اختبار بيحجزوا مقعد كانوا شغّالين طول النهار وبيرجعوا `BOOKING_DEADLINE_PASSED` أول ما الساعة تعدّي التسعة. والرسالة بتشاور على قاعدة حجز مش على الساعة، فأول ليلة تحصل كانت هتتصرف في تفتيش قاعدة الحجز. الساعة بقت مثبّتة لكل اختبار (سبت ٨ صباحًا القاهرة) في `Pest.php`.
- **2026-09-26** — **تصحيح أرقام المراحل في الخريطة.** الخريطة كانت بتحسب التقييمات Phase 9 والأمان Phase 10، والاتنين متأخرين مرحلة كاملة عن الـ MASTER_PLAN (9 = دورة حياة الرحلة · 10 = التقييمات · 11 = الأمان) — وصفّين كتبتهم أنا حطّوا الـ check-in والـ wait timer في 11. رقم غلط في ملف فريق تاني بيخطّط عليه معناه إنهم مستنيين شاشة مرحلة كاملة قبل ميعادها. اتضاف **جدول مراحل بالاسم** + اختبار بيطابقه على عناوين الـ MASTER_PLAN.
- **2026-09-26** — **التجميعتين (شاشة 9 و23) + السعر المقترح العادل (شاشة 24).** الترقيع من الخريطة خلص ٨ من ٨. وحدود السعر اتصححت لـ 5,000–12,000 قرش (تلات مصادر ضد الـ config). و**قراية جديدة لتعارض الفلوس:** المثال المحسوب في الـ Bible نفسه بيخلّي الراكبة تدفع 88 على مقعد بـ 80 — يعني **الـ Bible بيناقض نصّه ومع الشاشات**. القسم 8.1 في الخريطة فيه القراءتين المتماسكتين والقرار لسه للمستخدم.
- **2026-09-25** — **شريحة الأدمن (Livewire، قرار D4) — المسار الأساسي بقى ماشي.** لأول مرة راكب يقدر يتوثّق وسائق يقدر يتعمد في الإنتاج. دخول بـ MFA إجباري + منع إعادة استخدام كود TOTP + ٦ أدوار بصلاحيات في الكود + سجل تدقيق بيرفض قرار حساس من غير سبب. 33 اختبار جديد (المجموع 944). **٨ باجات حقيقية** أثناء البناء، أخطرهم: `sha256($ip)` ماكان بيحمي حاجة (مساحة IPv4 تتعدّ في ثواني)، وسر TOTP في الـ factory كان hex مش base32 فمفيش كود صحيح كان هيتحقق، وزائر مش مسجّل على أي صفحة داشبورد كان بياخد 500. وكمان أمّنت `laravel-request-docs` اللي المستخدم نزّله: صفحة الـ docs كانت هتبقى مكشوفة في الإنتاج وبتعرض SQL ولوجز.
- **2026-09-25** — **تعديل الخطة: الشغل بقى مربوط بالدايزين.** فتحنا الـ prototype فعلًا لأول مرة (فكّينا الـ bundle وقرينا كود الـ٤٧ شاشة + الـ٩ أقسام). طلع **`RAFEEQ_SCREEN_API_MAP.md`** + **`ScreenApiMapTest`** (58 اختبار بيمنعوا الخريطة تتعفّن زي مراجعة §23). **أهم اكتشاف: مفيش ولا endpoint للأدمن، يعني في الإنتاج محدش يقدر يعتمد سائق** — الترتيب اتعدّل وشريحة الأدمن بقت الجاية مش Phase 13. وتعارض فلوس اتكشف لازم يُحسم قبل Phase 8 (اتجاه رسوم المنصة ونسبتها). وقرار: تعارض قائمة الانتظار يتحل بتغيير الشاشة مش الكود.
- **2026-09-25** — **Phase 7 (طلبات المقاعد والحجوزات والمجموعات) كاملة.** 27 endpoint · **أخطر اختبار في المشروع اتقفل** (القفل على صف الرحلة، مثبَّت من تلات جهات) · الموافقة عملية واحدة للتجربة والالتزام (مشهد 10) · قائمة انتظار بترقية للـ inbox مش لحجز · نقطة التقاء مخصصة بانعطاف **محسوب عندنا** · المجموعة بخصوصية كاملة · حضور وغياب ومهلة مغادرة · أمر يومي تاني (`memberships:roll-forward`). 113 اختبار جديد (المجموع 849). **باجان حقيقيان خطيرين:** اللي ساب مجموعة عمره ما كان يقدر يرجع (موافقة مستهلكة ماسكة المكان للأبد)، وراكب لغى حجز عمره ما كان يقدر يتحجّز في نفس اليوم تاني — و**500 مش رفض**، لأن الكود والـ unique index كانوا بيتعارضوا. والباج الأول هو اللي كشف التاني.
- **2026-09-25** — **Phase 6 (محرك البحث والمطابقة ★) كاملة.** خط أنابيب بأربع مراحل (50,000 → 800 → 40 → ترتيب) · نموذج الـ 100 نقطة بسبعة مكوّنات · **الاستبعاد الصارم في الاستعلام نفسه** (فخ #15) · الطلب السرّي والإشعار من العرض ناحية الطلبات · كاش ساعة. 8 endpoints + 63 اختبار جديد (المجموع 736). باج حقيقي: N+1 لقطه `preventLazyLoading` — صفحة النتائج كانت هتعمل استعلام لكل سائق. **ملاحظة بيئة:** الـ suite وقف في منتصفه مرة لأن قرص C: امتلى (بيانات MySQL عليه) — مش مشكلة كود.
- **2026-09-23** — **Phase 5 (الأماكن والـ Corridors ونشر الرحلات) كاملة.** طبقة الجغرافيا كلها وراء `GeoQueryEngine` (معيار #7، أول تنفيذ فعلي) · 12 endpoint · 7 Actions · أفق متدحرج 30 يوم بأمر يومي · state machine كامل بحالات الحافة · ربط الـ corridors · بحث الأماكن. 73 اختبار جديد (المجموع 673)، منهم اختباران للـ DST على التوليد الحقيقي. باج حقيقي: `sometimes` + `required_with` ثقب في التحقق — إرسال نص إحداثي كان بيتقبل ويُتجاهل (معيار #41).
- **2026-09-23** — **Phase 4 (السائق والمركبات) كاملة.** 11 endpoint · 7 Actions · 3 Support · state machine · كشف تكرار على الـ hash · سجل تدقيق append-only · 63 اختبار جديد (المجموع 600). وبطلب المستخدم، الأخطاء المتكررة بقت **تتلقط آليًا** في `ConventionsTest` (4 فحوص) — ولقطت بقية فورًا. باج حقيقي: `firstOrNew` بيعمل mass-assignment للمفتاح اللي مستبعد عن قصد.
- **2026-09-23** — **Phase 3 (البروفايل والتوثيق) كاملة.** Verification Centre بالمستويات الأربعة · رفع مستندات آمن (فحص → تجريد ميتاداتا → تخزين خاص) · توثيق الجهة بنطاق الإيميل · بوابة التوثيق (`verified:` middleware) · `ReviewVerificationAction`. 5 endpoints + 64 اختبار جديد (المجموع 537). تصحيح ترقيم: الفصل 3 من الكتاب هو Phase **4** مش 3. باجان حقيقيان: المركز كان بيبلّغ الطريقة الافتراضية مش الفعلية، و3 حقول كانت خارجة بدون نوع في العقد (لقطهم `OpenApiDocumentTest`). ومعيار #35 اتوسّع بعد اكتشاف إن `shouldUse()` بيسرّب الـ guard الافتراضي بين الطلبات جوّه الاختبار.
- **2026-09-23** — **تسليم OpenAPI اتقفل** (§15.4/§18 بيحسبه مستحق من نهاية Phase 2): `config/scramble.php` + `BearerTokenSecurity` (الأمان مشتق من الـ middleware) + `DescribeErrorResponses` + `#[ApiErrors]` على كل endpoint + `composer openapi` + `OpenApiDocumentTest` (10 اختبارات). كشف باجين حقيقيين: `purpose`/`preferredLanguage` ماكانش عليهم قاعدة `string` أصلاً، وScramble كان بينشر التعليقات الداخلية كوصف الحقول للفريق الخارجي. معايير #38–#40 اتضافوا. (المجموع 473 خضرا)
- **2026-09-23** — قرار من المستخدم: أي رقم سياسة (زي الحد الأدنى للسن) يتعدّل من الـ settings مش من الكود. الحد الأدنى للسن وأطوال الاسم كانوا بيتقروا من `config` مباشرة في الـ FormRequest — مخالفة لمعيار #11 من ناحيتي. اتصلح بـ `ProfileSettings` accessor جديد + 11 اختبار بيثبتوا إن تغيير صف `platform_settings` بيغيّر السلوك فعلاً على الـ endpoints. و`auth.otp.driver` اتعلّم `DEPLOY-ONLY` صراحة مع اختبار بيثبت إنه مش قابل للتعديل من الـ settings. (المجموع 463 خضرا)
- **2026-09-20** — **Phase 2 (المصادقة والهوية) كاملة.** 11 endpoint · 9 Actions · 9 Support classes · 3 enums جديدة · 4 Resources · 2 middleware · migration واحدة · 71 اختبار جديد (المجموع 446 خضرا). اتقرا الفصل 2 كامل قبل الكود. تعارضان اتوضّحوا (طول الـ PIN 4 مش 6 حسب §13 · مزوّد الـ SMS لسه مفتوح فاتعمل له seam). باج حقيقي في السكيمة اتكشف واتصلح: `gender`/`registered_role` كانوا NOT NULL رغم إن الـ flow الموثّق ينشئ الصف من غيرهم.
- **2026-09-19** — مجموعة ① (الهوية والجلسات) كاملة: users/organizations/otp_challenges/devices/auth_sessions/security_events/user_consents/user_places/user_stats. قرارات مهمة اتاخدت: `auth_sessions` بدل `sessions` (تعارض اسم مع Laravel) · `SpatialPoint` cast مشترك للأعمدة الجغرافية · `dateTime()` بدل `timestamp()` للأعمدة الإجبارية من غير default · generated column لحل مشكلة `UNIQUE(phone, deleted_at)` · تأكيد MariaDB 10.4 متوافقة مع كل احتياجات الـ ERD.
- **2026-09-19** — بداية التنفيذ: قراءة الكتاب كامل، اعتماد الخطة، إنشاء ملف المتابعة.

---

## القسم 1 — Phase 0: الأساسات

| # | المهمة | الحالة | الملفات |
|---|---|---|---|
| 1 | تثبيت الحزم (Sanctum, Reverb, Spatie Permission, Larastan, Scramble) | ✅ | `composer.json` |
| 2 | إعدادات Model الصارمة + CarbonImmutable | ✅ | `app/Providers/AppServiceProvider.php` |
| 3 | `routes/api.php` + تسجيله | ✅ | `routes/api.php`, `bootstrap/app.php` |
| 4 | ApiResponse envelope + كتالوج أكواد الأخطاء + SetLocaleFromHeader | ✅ | `app/Http/Responses/`, `app/Http/Middleware/SetLocaleFromHeader.php` |
| 5 | Value Objects مشتركة (Money, PhoneNumber, Coordinate, DaysMask) | ✅ | `app/Domains/Shared/ValueObjects/` |
| 6 | هيكل الترجمة ar/en (validation/auth/passwords/pagination + errors) | ✅ | `lang/ar/`, `lang/en/` |
| 7 | ملف المتابعة ده | ✅ | `Rafeeq doc/RAFEEQ_PROGRESS.md` |

**معيار الانتهاء:** `composer install` ناجح · `php artisan test` أخضر · إعدادات الصرامة شغالة · الـ envelope عليه اختبار.

---

## القسم 2 — Phase 1: الداتابيز (14 مجموعة)

| # | المجموعة | الجداول | الحالة |
|---|---|---|---|
| 1 | الهوية والجلسات | users, organizations, otp_challenges, devices, auth_sessions, security_events, user_consents, user_places, user_stats | ✅ |
| 2 | الأدمن + التوثيق والثقة | admin_users(+roles/permissions), user_verifications, identity_documents, trust_scores | ✅ |
| 3 | السائق والمركبة | driver_profiles, vehicles, vehicle_documents, verification_logs | ✅ |
| 4 | الجغرافيا | places, corridors, corridor_stats, route_cache | ✅ |
| 5 | عروض التنقّل | commute_offers, commute_locations, commute_schedules, commute_rules, scheduled_trips | ✅ |
| 6 | المجموعات (جزء 1) | commute_groups, group_members | ✅ |
| 7 | الطلب والمطابقة | commute_demands, saved_searches, match_scores, match_notifications | ✅ |
| 8 | الطلبات والحجوزات | seat_requests, pickup_point_requests, bookings, booking_events | ✅ |
| 9 | المجموعات (جزء 2) | group_attendance, group_absences | ✅ |
| 10 | الفلوس | payment_methods, payments, payment_webhooks, driver_fee_ledger, driver_balances, payouts, refunds | ✅ |
| 11 | الرحلة الحية | trip_sessions, attendance, trip_locations, trip_wait_timers | ✅ |
| 12 | التقييم والثقة | ratings, rating_tags, review_reports | ✅ |
| 13 | الأمان | emergency_contacts, live_shares, safety_events, sos_events, incidents, incident_evidence, blocked_users, escort_windows | ✅ |
| 14 | التواصل والأدمن/التحليلات | notifications, notification_preferences, conversations, messages, admin_actions, support_tickets, platform_settings, feature_flags, analytics_events, recommendation_cache, demand_heatmap_cells | ✅ |
| — | Seeder السيناريو الكامل + اختبارات القيود الحرجة | | ✅ |

**معيار الانتهاء:** ✅ `migrate:fresh --seed` نظيف · ✅ كل اختبارات ERD §20 (207 اختبار) · ✅ اختبار DST · ⚠️ اختبار التزامن الكامل مؤجّل لـ Phase 7 (راجع "مؤجّلة عمدًا" فوق).

---

*آخر تحديث بواسطة: جلسة التنفيذ الحالية.*
