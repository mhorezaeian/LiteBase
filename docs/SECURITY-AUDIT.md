# Security audit — English summary

A line-by-line review of v1.0–1.1 found and fixed these issues (details below, in Persian):
**critical** well-known default admin password (now random per install) · **high** password-reset link poisoning via the `Host` header, data directory exposure when `.htaccess` is ignored (now hidden/random or outside the web root), superuser password change without the old password + long admin sessions, login brute-force / user-enumeration timing · **medium** e-mail enumeration via `filter`/`sort`, executable/HTML uploads, missing security headers, OTP/e-mail bombing, realtime & anonymous-write floods, racy `unique` checks · **low** token leakage in logs, unescaped base URL in the panel, heavy `expand`, proxy IP handling.

**Accepted / residual risks:** default CORS `*`; admin token in `localStorage` (mitigated by escaping + CSP, which needs `unsafe-inline` because the panel is one file); secrets stored in plain text in SQLite (protect the data directory); single admin account without 2FA; phone-number squatting unless sign-up is protected by OTP (use *OTP sign-up*); logs contain personal data; hosting/PHP security not covered.
The review was done by reading the code; **it is not a penetration test.** Please report problems privately (see [SECURITY.md](../SECURITY.md)).

---

# گزارش بررسی امنیتی LiteBase (نسخه‌ی 1.1.0)

روش: خواندن خط‌به‌خط کد (`index.php`، `admin.html`، `.htaccess`)، **بدون اجرای واقعی** (روی سرور بررسی‌کننده PHP نبود). همه‌ی اصلاحات باید روی هاست شما آزمایش شوند.

## حفره‌ها و وضعیت

| # | شدت | مشکل | اصلاح |
|---|---|---|---|
| S1 | بحرانی | رمز پیش‌فرض ثابت و عمومی (`Admin@12345`): هر کسی که زودتر از شما وارد می‌شد، با «تغییر اجباری» حساب مدیر را تصاحب می‌کرد | رمز اولیه‌ی **تصادفی ۱۶ کاراکتری برای هر نصب** در `INITIAL_ADMIN.txt`؛ نصب‌های قدیمی با رمز پیش‌فرض یک‌بار خودکار چرخانده می‌شوند؛ فایل بعد از تغییر رمز پاک می‌شود |
| S2 | بالا | مسموم‌سازی لینک ریست رمز: لینک ایمیل از هدر `Host` ساخته می‌شد | لینک فقط از `meta.appURL` (در اولین ورود مدیر خودکار تنظیم می‌شود)؛ اگر خالی باشد لینک حذف و فقط توکن ارسال می‌شود |
| S3 | بالا | اگر `.htaccess` نادیده گرفته شود (Nginx و...)، پوشه‌ی `data/` (دیتابیس، کلید JWT، لاگ‌ها، فایل‌ها) قابل دانلود بود | پوشه‌ی داده با **نام تصادفی مخفی** `.lbdata-…` (نصب‌های قدیمی خودکار تغییر نام می‌دهند)، بستن همه‌ی مسیرهای نقطه‌دار، `chmod 600` برای دیتابیس و کلید |
| S4 | بالا | با یک توکن مدیر دزدیده‌شده می‌شد رمز مدیر را بدون رمز فعلی عوض کرد؛ توکن مدیر ۱۴ روز اعتبار داشت؛ رمز ضعیف (۸ کاراکتر) مجاز بود | رمز فعلی الزامی، توکن مدیر ۲۴ ساعت، رمز مدیر حداقل ۱۰ کاراکتر با حروف و عدد |
| S5 | بالا | حدس رمز با تغییر ایمیل‌ها (password spraying) محدود نبود؛ تفاوت زمان پاسخ وجود کاربر را لو می‌داد | محدودیت ۴۰ تلاش ناموفق در ۱۵ دقیقه برای هر IP؛ بررسی هش همیشه انجام می‌شود (hash ساختگی برای کاربر ناموجود) |
| S6 | متوسط | شناسایی ایمیل کاربران با `filter` یا `sort` روی `email` در کالکشن‌های Auth حتی وقتی `emailVisibility=false` | فیلتر روی email فقط رکوردهای قابل‌مشاهده یا خود کاربر را برمی‌گرداند؛ `sort=email` برای غیرمدیر رد می‌شود |
| S7 | متوسط | آپلود: پسوند اجرایی (`.php` و...) حفظ می‌شد؛ HTML به‌صورت inline نمایش داده می‌شد؛ فایل‌های موقت پاک نمی‌شدند | پسوندهای اجرایی/سرور به `.txt` تبدیل می‌شوند؛ HTML/XML/JS همیشه attachment؛ پاک‌سازی فایل‌های موقت |
| S8 | متوسط | نبود هدرهای امنیتی (clickjacking، sniffing، CSP) | `Content-Security-Policy`، `X-Frame-Options: DENY` (پنل)، `nosniff`، `Referrer-Policy`، `HSTS` (HTTPS) |
| S9 | متوسط | بمباران OTP/ایمیل از IPهای مختلف (هزینه‌ی پیامک و آزار کاربر) | سقف ۱۰ OTP در ساعت برای هر مقصد و ۵ ایمیل در ساعت برای هر آدرس، مستقل از IP |
| S10 | متوسط | سیل اتصال Realtime و سیل نوشتن ناشناس | ۳۰ اتصال Realtime در دقیقه و ۱۲۰ نوشتن مهمان در دقیقه برای هر IP |
| S11 | متوسط | یکتایی فقط با SELECT بررسی می‌شد (race ⇒ رکورد تکراری) و `phone` یکتا نبود (اشتباه هویتی در OTP) | ایندکس UNIQUE واقعی در دیتابیس؛ `phone` در کالکشن‌های Auth همیشه یکتا |
| S12 | کم | توکن‌های داخل آدرس (`?token=`) در لاگ ثبت می‌شدند | ماسک شدن `token/password/key/secret/otp` در آدرس لاگ |
| S13 | کم | Base URL در راهنمای پنل بدون escape وارد HTML می‌شد | escape شد |
| S14 | کم | `expand` با `perPage=1000` می‌توانست سرور را سنگین کند | با `expand` حداکثر ۲۰۰ |
| S15 | کم | پشت Cloudflare/پراکسی همه‌ی کاربران یک IP حساب می‌شدند | ثابت `TRUSTED_IP_HEADER` (پیش‌فرض خاموش) |

## بررسی شد و مشکلی نبود
تزریق SQL (نام‌ها با regex اعتبارسنجی و quote می‌شوند، مقادیر bind می‌شوند)، path traversal در سرو فایل (`basename` و وجود رکورد)، mass assignment (فقط فیلدهای تعریف‌شده)، اعتبارسنجی JWT (`hash_equals`، نوع توکن، باطل شدن با تغییر رمز)، SSRF (آدرس سرویس‌ها فقط توسط مدیر، فقط http/https، بدون redirect)، XSS پنل (escape + CSP)، CSRF (توکن در هدر، بدون کوکی)، brute-force کد OTP، و ایزوله‌سازی پوشه‌ها (کاربر پوشه‌ی A در پوشه‌ی B مهمان است).

## ریسک‌های باقی‌مانده (اصلاح نشد؛ آگاهانه)
- **CORS پیش‌فرض `*`**: چون کوکی نداریم CSRF نداریم، اما در تولید به دامنه‌ی اپ محدود کنید.
- **توکن مدیر در localStorage**: در برابر XSS آسیب‌پذیر است؛ با escape و CSP کم‌خطر شده ولی CSP ناچار `unsafe-inline` دارد (کل پنل یک فایل است).
- **رمز SMTP، کلید بله و هدرهای پیامک به‌صورت متن ساده در SQLite**: رمزنگاری با کلیدی که کنارش است فایده ندارد؛ حفاظت از پوشه‌ی داده کافی‌ست.
- **`?diag=1` و `data.debug`** تا قبل از تغییر رمز اولیه اطلاعات فنی نشان می‌دهند (نسخه‌ی PHP و...). بعد از اولین تغییر رمز بسته می‌شوند.
- **رزرو شماره‌ی دیگران** هنگام ثبت‌نام باز: شماره قبل از فعال‌سازی حساب با OTP تأیید نمی‌شود؛ این منطق اپ شماست.
- یک حساب مدیر، بدون ۲FA؛ لاگ‌ها شامل اطلاعات شخصی (IP، ایمیل، شماره) هستند؛ SQLite تک‌نویسنده است و تحت سیل درخواست کند می‌شود؛ WAF ندارد؛ امنیت خود هاست و نسخه‌ی PHP بررسی نشده است.

## تست پس از نصب (۵ دقیقه)
1. `…/litebase/data/app.db` و `…/litebase/.lbdata-xxxx/app.db` باید ۴۰۳ یا ۴۰۴ بدهند (نه دانلود).
2. ورود با `Admin@12345` باید رد شود؛ رمز واقعی در `INITIAL_ADMIN.txt` است.
3. هدرهای `X-Content-Type-Options`، `Content-Security-Policy` و `X-Frame-Options` روی صفحه‌ی اصلی دیده شود.
4. بعد از تغییر رمز: `INITIAL_ADMIN.txt` پاک شده و `?diag=1` فقط health ساده برگرداند.
5. ۴۱ تلاش ورود غلط پشت‌سرهم باید ۴۲۹ بدهد.
