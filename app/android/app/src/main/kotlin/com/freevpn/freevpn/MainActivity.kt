package com.freevpn.freevpn

import android.app.LocaleManager
import android.app.StatusBarManager
import android.content.ComponentName
import android.os.LocaleList
import android.provider.Settings
import android.content.Intent
import android.graphics.drawable.Icon
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import com.freevpn.freevpn.tile.LastServer
import com.freevpn.freevpn.tile.TileStore
import com.freevpn.freevpn.tile.TunnelState
import com.freevpn.freevpn.tile.VpnTileService
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import java.security.KeyPairGenerator
import java.security.KeyStore
import java.security.PrivateKey
import java.security.MessageDigest
import java.security.Signature
import java.security.spec.ECGenParameterSpec

/**
 * پل StrongBox: کلید امضای ECDSA P-256 غیرقابل‌استخراج در AndroidKeyStore/StrongBox.
 * کانال: freevpn/strongbox — متدهای publicKey و sign.
 * سمت Dart: StrongBoxDeviceSigner.
 */
class MainActivity : FlutterActivity() {
    private val channelName = "freevpn/strongbox"
    private val tileChannelName = "freevpn/tile"
    private val alias = "freevpn_sign"

    companion object {
        const val ACTION_TILE_CONNECT = "com.freevpn.freevpn.action.TILE_CONNECT"
        const val ACTION_TILE_DISCONNECT = "com.freevpn.freevpn.action.TILE_DISCONNECT"
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        registerTutorialPlayer(flutterEngine.dartExecutor.binaryMessenger)
        registerAppUpdate(flutterEngine.dartExecutor.binaryMessenger)
        runCatching { DiagnosticCleanup.schedule(applicationContext) }
        val messenger = flutterEngine.dartExecutor.binaryMessenger
        MethodChannel(messenger, "freevpn/tunnel_diagnostics",
            io.flutter.plugin.common.StandardMethodCodec.INSTANCE, messenger.makeBackgroundTaskQueue())
            .setMethodCallHandler { call, result ->
                try {
                    when (call.method) {
                        "read" -> result.success(com.github.blueboytm.flutter_v2ray.v2ray.utils.TunnelEvents.read(this))
                        "readSupport" -> result.success(SupportEvents.update(this))
                        "writeSupport" -> result.success(SupportEvents.update(this, call.arguments as String))
                        else -> result.notImplemented()
                    }
                } catch (e: Exception) {
                    result.error("DIAGNOSTICS", e.javaClass.simpleName, null)
                }
            }
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, channelName)
            .setMethodCallHandler { call, result ->
                try {
                    when (call.method) {
                        "publicKey" -> result.success(publicKeyB64(call.argument<ByteArray>("challenge")))
                        "sign" -> result.success(sign(call.argument<String>("data") ?: ""))
                        // کلیدِ خراب (مثلاً پاک‌شده توسط سیستم) تا ابد همان خطا را می‌داد
                        "reset" -> {
                            val ks = keyStore()
                            if (ks.containsAlias(alias)) ks.deleteEntry(alias)
                            result.success(null)
                        }
                        "installId" -> result.success(installId())
                        else -> result.notImplemented()
                    }
                } catch (e: Exception) {
                    result.error("STRONGBOX_ERROR", e.message, null)
                }
            }

        // اکشنی که اپ را باز کرده (cold start) پیش از هر چیز ثبت می‌شود
        stashTileAction(intent)

        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, tileChannelName)
            .setMethodCallHandler { call, result ->
                try {
                    when (call.method) {
                        "otherVpnActive" -> result.success(
                            TileStore.vpnTransportUp(this) && !TileStore.isTunnelServiceRunning(this)
                        )
                        "saveLastServer" -> {
                            TileStore.writeLastServer(
                                this,
                                LastServer(
                                    remark = call.argument<String>("remark") ?: "",
                                    config = call.argument<String>("config") ?: "",
                                    premium = call.argument<Boolean>("premium") ?: false,
                                    blockedApps = ArrayList(
                                        call.argument<List<String>>("blockedApps") ?: emptyList()
                                    ),
                                    bypassSubnets = ArrayList(
                                        call.argument<List<String>>("bypassSubnets") ?: emptyList()
                                    ),
                                ),
                            )
                            result.success(null)
                        }
                        "setState" -> {
                            val s = call.argument<String>("state") ?: "DISCONNECTED"
                            TileStore.writeState(
                                this,
                                runCatching { TunnelState.valueOf(s) }
                                    .getOrDefault(TunnelState.DISCONNECTED),
                            )
                            result.success(null)
                        }
                        "consumePendingAction" -> result.success(TileStore.consumePendingAction(this))
                        "requestAddTile" -> requestAddTile(result)
                        "clearLastServer" -> {
                            TileStore.clearLastServer(this)
                            result.success(null)
                        }
                        "setAppLocale" -> {
                            setAppLocale(call.argument<String>("tag"))
                            result.success(null)
                        }
                        else -> result.notImplemented()
                    }
                } catch (e: Exception) {
                    result.error("TILE_ERROR", e.message, null)
                }
            }
    }

    /**
     * شناسه‌ی پایدارِ نصب برای ثبت‌نام: هشِ ANDROID_ID.
     *
     * ANDROID_ID برای هر کلیدِ امضای اپ + کاربر + گوشی یکتاست و با پاک کردن داده یا
     * نصبِ دوباره عوض نمی‌شود (فقط با factory reset). سرور با آن کاربرِ پنلِ قبلی را
     * پیدا می‌کند، وگرنه هر نصبِ دوباره سهمیه‌ی کاملِ تازه می‌گرفت. خامش هرگز از
     * گوشی بیرون نمی‌رود؛ فقط هشِ نمک‌خورده.
     */
    private fun installId(): String? {
        val raw = Settings.Secure.getString(contentResolver, Settings.Secure.ANDROID_ID)
        if (raw.isNullOrBlank()) return null
        val digest = MessageDigest.getInstance("SHA-256").digest("parsashonam-install:$raw".toByteArray())
        return digest.joinToString("") { "%02x".format(it) }
    }

    /**
     * «برگشت» در صفحه‌ی اولِ اپ: فقط به پس‌زمینه برو، Activity را نبند.
     *
     * پیش‌فرضِ فلاتر اینجا finish() است (FlutterActivity مالکِ OnBackPressedDispatcher
     * نیست)، یعنی engine از بین می‌رفت و بازکردنِ بعدی از صفر شروع می‌شد: اسپلش،
     * بارگذاریِ libsodium، ثبت‌نام و دریافتِ فهرست — همان «خیلی طول می‌کشد تا بالا بیاید».
     * برای اپِ VPN (مثل خانه) فقط کنار رفتن درست است.
     */
    override fun popSystemNavigator(): Boolean {
        moveTaskToBack(true)
        return true
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        stashTileAction(intent)
    }

    /**
     * اکشن آمده از تایل را در prefs می‌گذارد تا Dart موقع resume آن را مصرف کند.
     * خواندن از prefs قابل‌اتکاتر از خواندن Intent است، چون اگر Activity از قبل
     * زنده باشد مسیر onNewIntent با cold start فرق می‌کند.
     */
    private fun stashTileAction(i: Intent?) {
        val a = i?.action ?: return
        if (a == ACTION_TILE_CONNECT || a == ACTION_TILE_DISCONNECT) {
            TileStore.setPendingAction(this, a)
        }
    }

    /**
     * زبانِ مخصوص اپ در اندروید (۱۳+). متن‌های تایل و نوتیفیکیشن بیرون از فلاتر
     * رندر می‌شوند و فقط از locale خودِ اپ در اندروید پیروی می‌کنند؛ بدون این،
     * انتخاب زبان داخل اپ روی آن‌ها اثری نداشت.
     * tag خالی یعنی «زبان سیستم».
     *
     * چون configChanges در manifest شامل locale است، Activity بازسازی نمی‌شود و
     * فلاتر بدون وقفه ادامه می‌دهد.
     */
    private fun setAppLocale(tag: String?) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return
        val lm = getSystemService(LocaleManager::class.java) ?: return
        lm.applicationLocales =
            if (tag.isNullOrBlank()) LocaleList.getEmptyLocaleList()
            else LocaleList.forLanguageTags(tag)
    }

    /** دیالوگ سیستمی «این تایل را اضافه کن» — فقط اندروید ۱۳ به بالا. */
    private fun requestAddTile(result: MethodChannel.Result) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
            result.success(false)
            return
        }
        val sbm = getSystemService(StatusBarManager::class.java)
        if (sbm == null) {
            result.success(false)
            return
        }
        sbm.requestAddTileService(
            ComponentName(this, VpnTileService::class.java),
            getString(R.string.qs_tile_label),
            Icon.createWithResource(this, R.drawable.ic_tile_logo),
            { it.run() },
            { result.success(true) },
        )
    }

    private fun keyStore(): KeyStore = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }

    private fun ensureKey(challenge: ByteArray?) {
        val ks = keyStore()
        if (ks.containsAlias(alias) && challenge == null) return
        if (ks.containsAlias(alias) && challenge != null) ks.deleteEntry(alias) // بازتولید با attestation

        fun spec(strongBox: Boolean): KeyGenParameterSpec {
            val b = KeyGenParameterSpec.Builder(
                alias,
                KeyProperties.PURPOSE_SIGN or KeyProperties.PURPOSE_VERIFY,
            )
                .setAlgorithmParameterSpec(ECGenParameterSpec("secp256r1"))
                .setDigests(KeyProperties.DIGEST_SHA256)
            if (challenge != null) b.setAttestationChallenge(challenge)
            if (strongBox && Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                b.setIsStrongBoxBacked(true)
            }
            return b.build()
        }

        val kpg = KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, "AndroidKeyStore")
        try {
            kpg.initialize(spec(true))
            kpg.generateKeyPair()
        } catch (_: Exception) {
            // اگر StrongBox موجود نبود، به TEE معمولی fallback کن
            kpg.initialize(spec(false))
            kpg.generateKeyPair()
        }
    }

    /** base64 از SubjectPublicKeyInfo (همان چیزی که سرور با openssl انتظار دارد). */
    private fun publicKeyB64(challenge: ByteArray?): String {
        ensureKey(challenge)
        val encoded = keyStore().getCertificate(alias).publicKey.encoded
        return Base64.encodeToString(encoded, Base64.NO_WRAP)
    }

    /** امضای SHA256withECDSA؛ خروجی DER (سازگار با openssl_verify سرور). */
    private fun sign(data: String): ByteArray {
        val entry = keyStore().getEntry(alias, null) as KeyStore.PrivateKeyEntry
        val priv: PrivateKey = entry.privateKey
        return Signature.getInstance("SHA256withECDSA").run {
            initSign(priv)
            update(data.toByteArray(Charsets.UTF_8))
            sign()
        }
    }
}
