package com.freevpn.freevpn.tile

import android.app.ActivityManager
import android.content.Context
import android.content.Intent
import android.content.SharedPreferences
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.Build
import com.github.blueboytm.flutter_v2ray.v2ray.services.V2rayVPNService
import com.github.blueboytm.flutter_v2ray.v2ray.utils.AppConfigs
import com.github.blueboytm.flutter_v2ray.v2ray.utils.Utilities
import org.json.JSONArray
import java.io.File

internal enum class TunnelState { DISCONNECTED, CONNECTING, CONNECTED }

internal data class LastServer(
    val remark: String,
    val config: String,
    val premium: Boolean,
    val blockedApps: ArrayList<String>,
    val bypassSubnets: ArrayList<String>,
)

/**
 * حافظه و تشخیصِ وضعیت برای تایل Quick Settings.
 *
 * نکته‌ی تعیین‌کننده: سرویس تونل در پروسه‌ی جدای `:RunSoLibV2RayDaemon` اجرا می‌شود،
 * پس static‌های AppConfigs (از جمله V2RAY_STATE) در پروسه‌ی تایل بی‌اعتبارند و
 * هرگز نباید مبنای وضعیت قرار بگیرند. به‌جایش از پروب‌های مستقل از پروسه
 * (ActivityManager + TRANSPORT_VPN) و آینه‌ی ذخیره‌شده استفاده می‌کنیم.
 */
internal object TileStore {

    const val PREFS = "freevpn_tile"

    private const val K_REMARK = "remark"
    private const val K_CONFIG = "config"
    private const val K_VERIFIED = "verified_transport_v1"
    private const val K_PREMIUM = "premium"
    private const val K_BLOCKED = "blocked_apps"
    private const val K_BYPASS = "bypass_subnets"
    private const val K_STATE = "state"
    private const val K_STATE_AT = "state_at"
    private const val K_PENDING = "pending_action"

    /** پلاگین هر ۱ ثانیه heartbeat می‌فرستد؛ ۸ ثانیه سقف امنی برای «تازه بودن» است. */
    private const val HEARTBEAT_TTL_MS = 8_000L

    fun prefs(c: Context): SharedPreferences =
        c.applicationContext.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    // ---------- آخرین سرور (برای اتصال بدون بالا آمدن فلاتر) ----------

    fun writeLastServer(c: Context, s: LastServer) {
        prefs(c).edit()
            .putString(K_REMARK, s.remark)
            .putString(K_CONFIG, s.config)
            .putBoolean(K_VERIFIED, true)
            .putBoolean(K_PREMIUM, s.premium)
            .putString(K_BLOCKED, JSONArray(s.blockedApps as List<*>).toString())
            .putString(K_BYPASS, JSONArray(s.bypassSubnets as List<*>).toString())
            .apply()
    }

    /** سرورِ ذخیره‌شده دیگر معتبر نیست (مثلاً بعد از چرخش UUIDها)؛ تایل با آن وصل نشود. */
    fun clearLastServer(c: Context) {
        prefs(c).edit()
            .remove(K_VERIFIED).remove(K_REMARK).remove(K_CONFIG).remove(K_PREMIUM)
            .remove(K_BLOCKED).remove(K_BYPASS)
            .apply()
    }

    fun readLastServer(c: Context): LastServer? {
        val p = prefs(c)
        // Old snapshots may disable certificate checks or contain a plaintext tunnel.
        if (!p.getBoolean(K_VERIFIED, false)) {
            if (p.contains(K_CONFIG)) clearLastServer(c)
            return null
        }
        val config = p.getString(K_CONFIG, null) ?: return null
        if (config.isBlank()) return null
        return LastServer(
            remark = p.getString(K_REMARK, "") ?: "",
            config = config,
            premium = p.getBoolean(K_PREMIUM, false),
            blockedApps = jsonToList(p.getString(K_BLOCKED, null)),
            bypassSubnets = jsonToList(p.getString(K_BYPASS, null)),
        )
    }

    private fun jsonToList(raw: String?): ArrayList<String> {
        val out = ArrayList<String>()
        if (raw.isNullOrBlank()) return out
        try {
            val a = JSONArray(raw)
            for (i in 0 until a.length()) out.add(a.getString(i))
        } catch (_: Throwable) {
            // ورودی خراب: لیست خالی امن‌تر از کرش است
        }
        return out
    }

    // ---------- آینه‌ی وضعیت ----------

    fun writeState(c: Context, s: TunnelState) {
        prefs(c).edit()
            .putString(K_STATE, s.name)
            .putLong(K_STATE_AT, System.currentTimeMillis())
            .apply()
    }

    private fun cachedState(c: Context): TunnelState =
        try {
            TunnelState.valueOf(prefs(c).getString(K_STATE, null) ?: "DISCONNECTED")
        } catch (_: Throwable) {
            TunnelState.DISCONNECTED
        }

    private fun cacheIsFresh(c: Context): Boolean =
        System.currentTimeMillis() - prefs(c).getLong(K_STATE_AT, 0L) < HEARTBEAT_TTL_MS

    // ---------- اکشن معلق برای فلاتر ----------

    fun setPendingAction(c: Context, action: String) {
        prefs(c).edit().putString(K_PENDING, action).apply()
    }

    fun consumePendingAction(c: Context): String? {
        val p = prefs(c)
        val v = p.getString(K_PENDING, null)
        if (v != null) p.edit().remove(K_PENDING).apply()
        return v
    }

    // ---------- پروب‌های مستقل از پروسه ----------

    /**
     * از اندروید ۸ این متد فقط سرویس‌های خودِ اپ را برمی‌گرداند — همان چیزی که
     * می‌خواهیم — و حتی وقتی engine فلاتر بالا نیامده هم جواب می‌دهد.
     */
    @Suppress("DEPRECATION")
    fun isTunnelServiceRunning(c: Context): Boolean = try {
        val am = c.getSystemService(Context.ACTIVITY_SERVICE) as ActivityManager
        val target = V2rayVPNService::class.java.name
        am.getRunningServices(Int.MAX_VALUE).any { it.service.className == target }
    } catch (_: Throwable) {
        false
    }

    /** سیگنال تأییدی؛ به‌تنهایی کافی نیست چون VPN اپ دیگری هم می‌تواند بالا باشد. */
    fun vpnTransportUp(c: Context): Boolean = try {
        val cm = c.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
        val n = cm.activeNetwork
        n != null && cm.getNetworkCapabilities(n)
            ?.hasTransport(NetworkCapabilities.TRANSPORT_VPN) == true
    } catch (_: Throwable) {
        false
    }

    /** بدون geo assets هسته بالا نمی‌آید؛ کپی‌شان کارِ initializeV2Ray در اپ است. */
    fun geoAssetsReady(c: Context): Boolean = try {
        File(Utilities.getUserAssetsPath(c.applicationContext), "geosite.dat").exists()
    } catch (_: Throwable) {
        false
    }

    fun probe(c: Context): TunnelState {
        if (!isTunnelServiceRunning(c)) return TunnelState.DISCONNECTED
        if (vpnTransportUp(c)) return TunnelState.CONNECTED
        val cached = cachedState(c)
        if (cached == TunnelState.CONNECTED && cacheIsFresh(c)) return TunnelState.CONNECTED
        return TunnelState.CONNECTING
    }

    /** خواندن STATE از broadcast «V2RAY_CONNECTION_INFO» پلاگین. */
    fun stateFromBroadcast(i: Intent): TunnelState? {
        val raw: Any? = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            i.getSerializableExtra("STATE", AppConfigs.V2RAY_STATES::class.java)
        } else {
            @Suppress("DEPRECATION") i.getSerializableExtra("STATE")
        }
        return when (raw) {
            AppConfigs.V2RAY_STATES.V2RAY_CONNECTED -> TunnelState.CONNECTED
            AppConfigs.V2RAY_STATES.V2RAY_CONNECTING -> TunnelState.CONNECTING
            AppConfigs.V2RAY_STATES.V2RAY_DISCONNECTED -> TunnelState.DISCONNECTED
            else -> null
        }
    }
}
