<?php

namespace App\Services\Panel;

use RuntimeException;

/**
 * افزودنِ حجمِ تبلیغ شاید روی پنل نشسته باشد و تأیید نشد (پنل پس از ارسال قطع شد).
 * نه باید دوباره داد (دو برابر حجم) نه بی‌صدا گمش کرد؛ ادمین خبردار می‌شود.
 */
class AdCreditUncertain extends RuntimeException
{
}
