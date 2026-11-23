package com.freevpn.freevpn.tile

import android.app.ActivityOptions
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.graphics.drawable.Icon
import android.net.VpnService
import android.os.Build
import android.service.quicksettings.Tile
import android.service.quicksettings.TileService
import androidx.annotation.RequiresApi
import com.freevpn.freevpn.MainActivity
import com.freevpn.freevpn.R
import com.github.blueboytm.flutter_v2ray.v2ray.V2rayController
import com.github.blueboytm.flutter_v2ray.v2ray.utils.AppConfigs

/**
 * تایل روشن/خاموش کردن VPN در منوی کشویی.
 *
 * عمداً تایلِ ACTIVE اعلام نشده: در آن حالت سیستم فقط موقع کلیک bind می‌کند و اگر
 * تونل بیرون از دید اپ بمیرد تایل تا ابد روشن می‌ماند. در حالت عادی هر بار شید
 * باز شود onStartListening صدا زده می‌شود و وضعیت خودترمیم است.
 */
@RequiresApi(Build.VERSION_CODES.N)
class VpnTileService : TileService() {

    private var heartbeat: BroadcastReceiver? = null

    // ---------- چرخه‌ی عمر ----------

    override fun onTileAdded() {
        super.onTileAdded()
        render(TileStore.probe(this))
    }

    override fun onStartListening() {
        super.onStartListening()
        render(TileStore.probe(this))
        registerHeartbeat()
    }

    override fun onStopListening() {
        unregisterHeartbeat()
        super.onStopListening()
    }

    override fun onDestroy() {
        unregisterHeartbeat()
        super.onDestroy()
    }

    // ---------- کلیک ----------

    override fun onClick() {
        super.onClick()
        when (TileStore.probe(this)) {
            TunnelState.CONNECTED, TunnelState.CONNECTING -> stopTunnel()
            TunnelState.DISCONNECTED -> startTunnel()
        }
    }

    private fun startTunnel() {
        val saved = TileStore.readLastServer(this)

        // هیچ‌کدام از این‌ها از داخل تایل قابل حل نیست → اپ را باز کن.
        val mustOpenApp =
            saved == null ||
                saved.premium ||                      // پشت گیت تبلیغِ AppState است
                VpnService.prepare(this) != null ||   // رضایت VPN گرفته نشده (از تایل نمایش‌پذیر نیست)
                !hasNotificationPermission() ||       // وگرنه startForeground اصلاً صدا زده نمی‌شود
                !TileStore.geoAssetsReady(this)       // geoip/geosite هنوز کپی نشده‌اند

        if (mustOpenApp) {
            openApp(MainActivity.ACTION_TILE_CONNECT)
            return
        }

        render(TunnelState.CONNECTING)
        try {
            // این‌ها static per-process هستند و در پروسه‌ی تایل خالی‌اند. اگر پر نشوند
            // آیکن نوتیفیکیشن صفر می‌شود، startForeground در پروسه‌ی daemon می‌ترکد و
            // چون با startForegroundService استارت شده، کل اپ کرش می‌کند.
            AppConfigs.V2RAY_CONNECTION_MODE = AppConfigs.V2RAY_CONNECTION_MODES.VPN_TUN
            AppConfigs.APPLICATION_NAME = getString(R.string.app_name)
            AppConfigs.APPLICATION_ICON =
                resources.getIdentifier("ic_stat_logo", "drawable", packageName)
            AppConfigs.NOTIFICATION_DISCONNECT_BUTTON_NAME = getString(R.string.qs_disconnect)

            V2rayController.StartV2ray(
                applicationContext,
                saved!!.remark,
                saved.config,
                saved.blockedApps,
                saved.bypassSubnets,
            )
            TileStore.writeState(this, TunnelState.CONNECTING)
        } catch (t: Throwable) {
            // مثلاً ForegroundServiceStartNotAllowedException روی اندروید ۱۲+
            TileStore.writeState(this, TunnelState.DISCONNECTED)
            render(TunnelState.DISCONNECTED)
            openApp(MainActivity.ACTION_TILE_CONNECT)
        }
    }

    private fun stopTunnel() {
        render(TunnelState.DISCONNECTED)
        try {
            AppConfigs.V2RAY_CONNECTION_MODE = AppConfigs.V2RAY_CONNECTION_MODES.VPN_TUN
            V2rayController.StopV2ray(applicationContext)
            TileStore.writeState(this, TunnelState.DISCONNECTED)
        } catch (t: Throwable) {
            openApp(MainActivity.ACTION_TILE_DISCONNECT)
        }
    }

    // ---------- رندر ----------

    private fun render(state: TunnelState) {
        val tile: Tile = qsTile ?: return // خارج از پنجره‌ی listening همیشه null است
        tile.icon = Icon.createWithResource(this, R.drawable.ic_tile_logo)
        tile.label = getString(R.string.qs_tile_label)

        val subtitle: String
        when (state) {
            TunnelState.CONNECTED -> {
                tile.state = Tile.STATE_ACTIVE
                val remark = TileStore.readLastServer(this)?.remark.orEmpty()
                subtitle = if (remark.isBlank()) getString(R.string.app_name) else remark
            }
            TunnelState.CONNECTING -> {
                // روشن می‌ماند تا کلیک دوم به‌معنای «لغو/قطع» باشد
                tile.state = Tile.STATE_ACTIVE
                subtitle = getString(R.string.qs_state_connecting)
            }
            TunnelState.DISCONNECTED -> {
                tile.state = Tile.STATE_INACTIVE
                subtitle = getString(R.string.qs_state_off)
            }
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) tile.subtitle = subtitle
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) tile.stateDescription = subtitle
        tile.updateTile()
    }

    // ---------- ضربان وضعیت ----------

    private fun registerHeartbeat() {
        if (heartbeat != null) return
        val r = object : BroadcastReceiver() {
            override fun onReceive(ctx: Context?, i: Intent?) {
                val s = i?.let { TileStore.stateFromBroadcast(it) } ?: return
                // «متصل» را فقط وقتی باور کن که سرویس خودمان هم واقعاً بالا باشد
                val safe = if (s != TunnelState.DISCONNECTED &&
                    !TileStore.isTunnelServiceRunning(this@VpnTileService)
                ) TunnelState.DISCONNECTED else s
                TileStore.writeState(this@VpnTileService, safe)
                render(safe)
            }
        }
        val filter = IntentFilter("V2RAY_CONNECTION_INFO")
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            // رسیورِ خودِ پلاگین EXPORTED است؛ مالِ ما نباید باشد تا اپ دیگری
            // نتواند با جعل این broadcast وضعیت تایل را دستکاری کند.
            registerReceiver(r, filter, Context.RECEIVER_NOT_EXPORTED)
        } else {
            @Suppress("UnspecifiedRegisterReceiverFlag")
            registerReceiver(r, filter)
        }
        heartbeat = r
    }

    private fun unregisterHeartbeat() {
        heartbeat?.let { try { unregisterReceiver(it) } catch (_: Throwable) {} }
        heartbeat = null
    }

    // ---------- کمکی ----------

    private fun hasNotificationPermission(): Boolean =
        Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            checkSelfPermission(android.Manifest.permission.POST_NOTIFICATIONS) ==
            PackageManager.PERMISSION_GRANTED

    private fun openApp(action: String) {
        // برای حالتی که Activity از قبل زنده است و Intent تازه پردازش نمی‌شود
        TileStore.setPendingAction(this, action)

        val intent = Intent(this, MainActivity::class.java).apply {
            this.action = action
            addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP)
        }
        val flags = PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT

        val launch = Runnable {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
                // اندروید ۱۴+: overloadِ Intent استثنا پرتاب می‌کند و باید PendingIntent داد.
                // اندروید ۱۵+ هم دیگر امتیاز background-activity-start را ضمنی نمی‌دهد،
                // پس صریح opt-in می‌کنیم.
                val opts = ActivityOptions.makeBasic()
                    .setPendingIntentCreatorBackgroundActivityStartMode(
                        ActivityOptions.MODE_BACKGROUND_ACTIVITY_START_ALLOWED
                    )
                    .toBundle()
                val pi = PendingIntent.getActivity(this, 1001, intent, flags, opts)
                startActivityAndCollapse(pi)
            } else {
                @Suppress("DEPRECATION")
                startActivityAndCollapse(intent)
            }
        }

        if (isSecure && isLocked) unlockAndRun(launch) else launch.run()
    }
}
