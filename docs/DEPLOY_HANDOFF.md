# دليل الرفع وإعطاء الحسابات (لمسؤول الـ Deployment)

هذا الملف يشرح بالترتيب شلون ترفع النظام على السيرفر، وشلون تطلع الحسابات الأولى وتعطي الصلاحيات.
التفاصيل التقنية الكاملة (الإعدادات، nginx، المراقبة، النسخ الاحتياطي) موجودة في
[`DEPLOYMENT.md`](DEPLOYMENT.md)، وقائمة الأمان قبل الإطلاق في [`SECURITY.md`](SECURITY.md).

> **اقرا القسم 2 (المفاتيح) قبل أي شي.** فقدان مفتاح الشكاوى يعني كل الشكاوى تصير غير قابلة للقراءة للأبد.

---

## 0. شنو عدنا

| الجزء | المجلد | شنو هو |
|---|---|---|
| الباكيند (API) | `hr-back` | Laravel 13 / PHP 8.5 / PostgreSQL 18 |
| الفرونت | `hr-front` | React + Vite، يتبني ملفات ثابتة (`dist/`) وهو PWA |

الفكرة الموصى بيها: **دومين واحد** مثل `hr.<domain>`:
- يخدم ملفات الفرونت (`dist/`).
- ويحوّل كل `/api/v1/...` و `/iclock/...` للباكيند.

ليش؟ كوكي تجديد الجلسة `SameSite=Strict`، فلازم الفرونت والـ API يكونون بنفس الموقع.

---

## 1. قرارات قبل ما تبدي

- [ ] الدومين (مثلًا `hr.company.iq`) وشهادة HTTPS (Let's Encrypt أو من الـ Load Balancer).
- [ ] قاعدة البيانات: PostgreSQL 18، المنطقة الزمنية `Asia/Baghdad`.
- [ ] الإيميل: يبقى مطفي (`MAIL_ENABLED=false`) لو نشغّل SMTP؟ إذا مطفي:
  - ماكو "نسيت كلمة السر" بالإيميل.
  - إعادة كلمة السر تصير من الـ HR أو بأمر على السيرفر (القسم 7).
- [ ] وين تنحفظ النسخ الاحتياطية (مشفّرة، وبره السيرفر).
- [ ] منو يحتفظ بنسخة ورقية/أوفلاين من المفاتيح (القسم 2).
- [ ] جهاز البصمة: يتأجل لآخر شي ويتجرب على الجهاز الحقيقي (`HR_DEVICE_PUSH_ENABLED=false` لحد ذاك الوقت).

---

## 2. المفاتيح (أخطر جزء)

| المفتاح | شنو يعتمد عليه | القاعدة |
|---|---|---|
| `HR_COMPLAINTS_KEY` (أو ملف `HR_COMPLAINTS_KEY_FILE`) | تشفير كل الشكاوى ومرفقاتها | **لا يتغيّر ولا يضيع أبدًا.** يختلف عن `APP_KEY`. يتحفظ بره `.env` وبره مجلد البرنامج، ونسخة أوفلاين. |
| `APP_KEY` | التشفير، الروابط الموقّعة | نسخة أوفلاين. لا تغيّره إلا بالطريقة الموثّقة (`APP_PREVIOUS_KEYS`). |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` | إشعارات المتصفح | تتولّد مرة وحدة. تغييرها يلغي كل اشتراكات الإشعارات. |

توليدها:

```bash
php artisan key:generate --show                                                               # APP_KEY
php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'                            # مفتاح الشكاوى
php -r 'require "vendor/autoload.php"; print_r(Minishlink\WebPush\VAPID::createVapidKeys());'  # VAPID
```

ملف `.env` صلاحياته `chmod 600`، ولا يرفع على git أبدًا.

---

## 3. السيرفر

- Ubuntu LTS، PHP 8.5 (FPM + CLI)، Composer 2، nginx، systemd، Node **24** (لبناء الفرونت بس).
- إضافات PHP: `pdo_pgsql bcmath mbstring intl gd zip xml curl fileinfo openssl ctype tokenizer opcache` (و`gmp` مستحسن).
- الجدار الناري:
  - 443 مفتوح.
  - 80 بس لشهادة Let's Encrypt (ولـ `/iclock/*` إذا جهاز البصمة HTTP).
  - بورت قاعدة البيانات مسدود عن الإنترنت.

---

## 4. رفع الباكيند

```bash
# 1) الكود
git clone <repository> /srv/hr-back && cd /srv/hr-back
composer install --no-dev --optimize-autoloader

# 2) الإعدادات
cp .env.example .env && chmod 600 .env
#    عبّي كل قيمة مكتوب جنبها "production" (الجدول بالقسم 5 من DEPLOYMENT.md)، أهمها:
#    APP_ENV=production  APP_DEBUG=false  APP_URL=https://hr.<domain>
#    FRONTEND_URL=https://hr.<domain>  CORS_ALLOWED_ORIGINS=https://hr.<domain>
#    HR_REFRESH_COOKIE_SECURE=true  TRUSTED_PROXIES=127.0.0.1
#    DB_*  و  HR_COMPLAINTS_KEY_FILE=/etc/hr/complaints.key
#    HR_ADMIN_NAME / HR_ADMIN_EMAIL / HR_ADMIN_PASSWORD  (أول مسؤول نظام)

# 3) المفاتيح
php artisan key:generate          # واحفظ APP_KEY أوفلاين فورًا
#    ملف مفتاح الشكاوى: /etc/hr/complaints.key  (owner root, group www-data, chmod 440) + نسخة أوفلاين

# 4) قاعدة البيانات (بالإنتاج يشتغل بس الـ seeders الآمنة)
php artisan migrate --force
php artisan db:seed --force
php artisan identity:sync-role-defaults

# 5) الصلاحيات والكاش
chown -R www-data: storage bootstrap/cache && chmod -R ug+rwX storage bootstrap/cache
php artisan optimize
php artisan about                 # لازم: Environment = production و Debug = OFF

# 6) الفحص النهائي (لازم ينجح قبل فتح الموقع)
php artisan hr:production-check
```

> ❌ لا تشغّل `storage:link`: كل الملفات خاصة وتنطلب بروابط مؤقتة.

---

## 5. رفع الفرونت

```bash
git clone <repository> /srv/hr-front-src && cd /srv/hr-front-src
cp .env.example .env              # VITE_API_BASE_URL=/api/v1  (نفس الدومين)
npm ci
npm run build                     # يطلع المجلد dist/
rsync -a --delete dist/ /srv/hr-front/
```

إعداد nginx للدومين الواحد (مثال). الباكيند هو نفس الـ server block الموجود بالقسم 6 من `DEPLOYMENT.md`، بس يسمع داخليًا على `127.0.0.1:8080` بدون SSL (بدّل `listen 443 ssl` بـ `listen 127.0.0.1:8080` واحذف أسطر الشهادة)، والـ HTTPS يكون هنا:

```nginx
server {
    listen 443 ssl http2;
    server_name hr.example.com;
    root /srv/hr-front;

    ssl_certificate     /etc/letsencrypt/live/hr.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/hr.example.com/privkey.pem;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    client_max_body_size 12m;

    # الـ API وجهاز البصمة → الباكيند
    location /api/   { proxy_pass http://127.0.0.1:8080; include proxy_params; }
    location /iclock/ { proxy_pass http://127.0.0.1:8080; include proxy_params; }

    # الـ PWA: هاي الملفات لازم ما تتخزن، حتى يوصل التحديث للمستخدمين
    location = /sw.js               { add_header Cache-Control "no-cache"; try_files $uri =404; }
    location = /index.html          { add_header Cache-Control "no-cache"; }
    location = /manifest.webmanifest { add_header Cache-Control "no-cache"; try_files $uri =404; }

    # ملفات البناء (أسماؤها فيها hash) تتخزن سنة
    location /assets/ { add_header Cache-Control "public, max-age=31536000, immutable"; try_files $uri =404; }

    # كل المسارات الثانية ترجع للتطبيق
    location / { try_files $uri /index.html; }
}
```

> `proxy_params` يرسل `X-Forwarded-For` و `X-Forwarded-Proto`. لهذا `TRUSTED_PROXIES` بالباكيند لازم يحتوي عنوان هذا البروكسي (`127.0.0.1` إذا على نفس السيرفر).

بعد كل تحديث للفرونت، المستخدمين يطلعلهم ديالوك **"يتوفر إصدار جديد"** ويضغطون "تحديث الآن".

---

## 6. الأشياء اللي لازم تشتغل دائمًا

**عامل الطابور (Queue worker):** الإشعارات، التصديرات والاستيرادات تعتمد عليه.
- ملف الـ systemd الجاهز موجود بالقسم 7 من `DEPLOYMENT.md`.
- التشغيل: `systemctl enable --now hr-queue`.

**المجدول (Scheduler):** سطر cron واحد:

```cron
* * * * * www-data cd /srv/hr-back && php artisan schedule:run >> /dev/null 2>&1
```

بدون المجدول ما تشتغل:
- الإجازات الشهرية والسنوية،
- تذكيرات الموافقات وتصعيدها،
- إغلاق أيام الحضور،
- تجديد العقود،
- التقييمات الشهرية.

للتأكد: `php artisan schedule:list`.

---

## 7. الحسابات والصلاحيات

### 7.1 الأدوار

| الدور | منو | منو يعطيه |
|---|---|---|
| `system_admin` مسؤول النظام | إدارة المستخدمين والأدوار والإعدادات وسجل التدقيق. **ما يشوف بيانات الموظفين.** | الأول من `.env`. بعدين مسؤول النظام أو المدير التنفيذي يضيفون حسابات مسؤولين بدون سجل موظف. |
| `hr` الموارد البشرية | كل شي يخص الموظفين: الإضافة، العقود، الإجازات، الحضور، التقييمات، الإنذارات، الأقسام… | الأول بأمر على السيرفر (7.2). بعدين المدير التنفيذي من داخل التطبيق. |
| `ceo` المدير التنفيذي | يشوف الشركة كلها، يصدر كتب الشكر، يعطي الأدوار الحساسة | الأول بأمر على السيرفر. واحد بس بالنظام. |
| `deputy_ceo` المعاون | قرارات تجديد العقود، متابعة الأداء | المدير التنفيذي من داخل التطبيق. واحد بس، وما يكون نفس المدير التنفيذي. |
| `storekeeper` أمين المخزن | المخزن والعهد والجرد | الـ HR من داخل التطبيق |
| `employee` موظف | الأشياء الخاصة بيه بس | تلقائيًا ويّا كل موظف ينضاف |

**رئيس القسم مو دور:** أي موظف يتعيّن رئيس قسم من صفحة "الأقسام"، يصير تلقائيًا:
- يوافق على طلبات قسمه،
- يقيّم موظفيه،
- يصدر تعاميم لقسمه.

**قواعد ثابتة:**
- **محد يعطي نفسه دور.**
- **محد يعيّن نفسه رئيس قسم.**
- **محد يعدّل سجله بنفسه.**
- **أي حساب عنده دور غير `system_admin` لازم يكون مربوط بسجل موظف.**

### 7.2 أول تشغيل: الحسابات بالترتيب

**الخطوة 1: مسؤول النظام**
- ينسوى تلقائيًا من `db:seed` بالقيم `HR_ADMIN_*`.
- ادخل بيه وغيّر كلمة السر فورًا.
- بعدها احذف `HR_ADMIN_PASSWORD` من `.env` وشغّل `php artisan config:cache`.

**الخطوة 2: أول موظف HR**

بالبداية ماكو أحد يكدر يضيف موظفين، لأن إضافة الموظفين صلاحية HR، والـ HR نفسه لازم يكون موظف. لهذا أول واحد ينسوى من السيرفر مرة وحدة:

```bash
cd /srv/hr-back
php artisan tinker
```

داخل tinker (غيّر الاسم والإيميل والقسم):

```php
$d = Modules\Organization\Models\Department::firstOrCreate(['code' => 'HR'], ['name_ar' => 'الموارد البشرية', 'is_active' => true]);
$j = Modules\Organization\Models\JobTitle::firstOrCreate(['name_ar' => 'مدير الموارد البشرية'], ['is_active' => true]);
$r = app(Modules\Employees\Actions\CreateEmployee::class)->handle([
    'full_name_ar' => 'الاسم الكامل', 'gender' => 'male', 'email' => 'hr@company.iq',
    'department_id' => $d->id, 'job_title_id' => $j->id,
    'hire_date' => now()->toDateString(), 'employment_type' => 'permanent',
]);
echo $r['temporary_password'];   // كلمة سر مؤقتة: تنطبع مرة وحدة، سلّمها لصاحبها بيده
exit
```

بعدين أعطيه دور الـ HR:

```bash
php artisan identity:grant-role hr@company.iq hr
```

> جربنا هاي الطريقة على نسخة من قاعدة البيانات، وتشتغل بقواعد النظام نفسها (رقم وظيفي، سجل تدقيق، حساب بكلمة سر مؤقتة).

**الخطوة 3: الـ HR يدخل ويبدي الشغل من التطبيق:**
1. الأقسام والمسميات الوظيفية.
2. الموظفين: واحد واحد، أو **استيراد Excel** من "استيراد الموارد البشرية".
3. الأرصدة الافتتاحية والعقود.
4. ربط أرقام البصمة.

كل موظف جديد ينسوى إله حساب بكلمة سر مؤقتة **تطلع مرة وحدة بس**. الـ HR يسلّمها للموظف بيده.

**الخطوة 4: المدير التنفيذي**
- الـ HR يضيفه كموظف (قسم "الإدارة العليا" مثلًا).
- بعدين من السيرفر:

```bash
php artisan identity:grant-role ceo@company.iq ceo
```

**الخطوة 5: الباقين من داخل التطبيق:**
- **المعاون، و HR إضافي:** المدير التنفيذي يعطيهم من "إدارة المستخدمين".
- **أمين المخزن:** الـ HR يعطيه.
- **رؤساء الأقسام:** الـ HR يعيّنهم من صفحة "الأقسام".

**الخطوة 6:** شغّل هذا مرة وحدة، حتى تنفتح تقييمات الشهر الماضي مباشرة:

```bash
php artisan performance:open-cycle
```

### 7.3 الشغل اليومي على الحسابات

| تريد | شلون |
|---|---|
| موظف جديد | الـ HR من صفحة "الموظفين" ← إضافة موظف. يطلع حسابه ويّاه بكلمة سر مؤقتة. |
| موظف عادي نسى كلمة السر | الـ HR من "إدارة المستخدمين" ← كلمة سر مؤقتة. تطلع مباشرة بس لحساب **ما انستخدم بعد**. الحساب المستخدم ينبعثله رابط على إيميله، وهذا يحتاج الإيميل شغّال. **إذا الإيميل مطفي:** `php artisan identity:reset-password <email>` من السيرفر (يشتغل لأي حساب فعّال). |
| نسى كلمة السر (CEO / معاون / HR / مسؤول نظام) | **من السيرفر بس:** `php artisan identity:reset-password <email>`. تنطبع كلمة سر لمرة وحدة، والحساب يطلع من كل الأجهزة. |
| تغيير إيميل حساب حساس (CEO / معاون / HR / مسؤول نظام) | **من السيرفر بس:** `php artisan identity:change-email <old> <new>`. من الشاشة مرفوض عمدًا. |
| إعطاء أو سحب دور من السيرفر | `php artisan identity:grant-role <email> <role>` / `identity:revoke-role <email> <role>` |
| نقل كرسي المدير التنفيذي لشخص ثاني | أول `identity:revoke-role <القديم> ceo`، بعدين `identity:grant-role <الجديد> ceo` |
| موظف ترك الشركة | الـ HR ينهي خدمته من صفحته. حسابه يتعطّل تلقائيًا، وعقده ينتهي بنفس التاريخ، وينفتح إخلاء الطرف. **لا تحذف حسابات.** |

> إعطاء دور حساس (CEO، معاون، HR، مسؤول نظام) يطلّع صاحب الحساب من كل الأجهزة، فلازم يسجّل دخول من جديد. هذا طبيعي.

---

## 8. ممنوعات بالإنتاج

- ❌ `php artisan db:seed --class=DemoDataSeeder`: هاي بيانات تجريبية للتطوير بس. **لا تنشغل على السيرفر الحقيقي أبدًا.**
- ❌ `demo:attendance`: يرفض يشتغل بالإنتاج أصلًا، ومجدوله ما ينضاف بالإنتاج.
- ❌ `APP_DEBUG=true` أو `MAIL_MAILER=log`: الثاني يكتب روابط إعادة كلمة السر باللوكات.
- ❌ تغيير `HR_COMPLAINTS_KEY` أو `APP_KEY` أو مفاتيح VAPID بدون الطريقة الموثّقة.
- ❌ إرسال كلمات السر المؤقتة بالواتساب أو الإيميل. تتسلّم باليد.
- ❌ `migrate:fresh` أو أي أمر يمسح الجداول على قاعدة الإنتاج.

---

## 9. التحديثات (كل رفع جديد)

```bash
# الباكيند
cd /srv/hr-back
php artisan down
git pull && composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan identity:sync-role-defaults
php artisan optimize
php artisan queue:restart
php artisan up
php artisan hr:production-check

# الفرونت
cd /srv/hr-front-src && git pull && npm ci && npm run build && rsync -a --delete dist/ /srv/hr-front/
```

قبل كل `migrate` خذ نسخة احتياطية من قاعدة البيانات.

---

## 10. قائمة يوم الإطلاق

- [ ] قائمة الأمان في `SECURITY.md` كاملة.
- [ ] `php artisan hr:production-check` ينجح.
- [ ] مسؤول النظام غيّر كلمة السر، و `HR_ADMIN_PASSWORD` انحذف من `.env`.
- [ ] أول HR وأول CEO انسووا (القسم 7.2).
- [ ] الـ HR استورد الموظفين والأرصدة والعقود، وربط أرقام البصمة.
- [ ] `performance:open-cycle` انشغل مرة وحدة بعد الاستيراد.
- [ ] الـ queue worker والمجدول شغّالين (`/up` يرجع OK).
- [ ] جهاز البصمة انجرب على الحقيقي، وبعدها بس `HR_DEVICE_PUSH_ENABLED=true`.
- [ ] تجربة استرجاع نسخة احتياطية سوّيناها مرة وحدة على الأقل.
- [ ] نسخ المفاتيح الأوفلاين بمكان آمن، وعند شخصين.
