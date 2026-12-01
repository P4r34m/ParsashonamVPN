package com.freevpn.freevpn

import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.Canvas
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import java.io.ByteArrayOutputStream
import java.text.Collator

internal data class AppRouting(val mode: String, val bypass: Set<String>, val only: Set<String>) {
    fun values() = mapOf("mode" to mode, "bypass" to bypass.sorted(), "only" to only.sorted())

    fun active(context: Context): Pair<ArrayList<String>, ArrayList<String>> {
        return when (mode) {
            "off" -> Pair(arrayListOf(), arrayListOf())
            "bypass" -> Pair(ArrayList(bypass), arrayListOf())
            "only" -> {
                val pm = context.packageManager
                val installed = only.filter { pkg ->
                    try {
                        pkg != context.packageName && pm.getApplicationInfo(pkg, 0).enabled
                    } catch (_: PackageManager.NameNotFoundException) {
                        false
                    }
                }
                check(installed.isNotEmpty()) { "NO_SELECTED_APPS" }
                Pair(arrayListOf(), ArrayList(installed))
            }
            else -> error("Invalid routing mode")
        }
    }

    companion object {
        private fun prefs(context: Context) =
            context.getSharedPreferences("per_app_routing", Context.MODE_PRIVATE)

        @Synchronized
        fun load(context: Context): AppRouting {
            val p = prefs(context)
            return AppRouting(p.getString("mode", "off")!!,
                p.getStringSet("bypass", emptySet())!!.toSet(),
                p.getStringSet("only", emptySet())!!.toSet())
        }

        @Synchronized
        fun save(context: Context, routing: AppRouting) {
            require(routing.mode in setOf("off", "bypass", "only"))
            require(context.packageName !in routing.only && context.packageName !in routing.bypass)
            routing.active(context)
            check(prefs(context).edit().putString("mode", routing.mode)
                .putStringSet("bypass", routing.bypass).putStringSet("only", routing.only).commit())
        }
    }
}

private fun launcherApps(context: Context): List<Map<String, Any?>> {
    val pm = context.packageManager
    val intent = Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_LAUNCHER)
    val collator = Collator.getInstance()
    return pm.queryIntentActivities(intent, 0)
        .map { it.activityInfo.applicationInfo }
        .filter { it.packageName != context.packageName && it.enabled }
        .distinctBy { it.packageName }
        .map { app ->
            val icon = runCatching {
                val drawable = app.loadIcon(pm)
                val bmp = Bitmap.createBitmap(48, 48, Bitmap.Config.ARGB_8888)
                try {
                    drawable.setBounds(0, 0, bmp.width, bmp.height)
                    drawable.draw(Canvas(bmp))
                    ByteArrayOutputStream().use {
                        bmp.compress(Bitmap.CompressFormat.PNG, 100, it)
                        it.toByteArray()
                    }
                } finally {
                    bmp.recycle()
                }
            }.getOrNull()
            mapOf("package" to app.packageName, "label" to app.loadLabel(pm).toString(), "icon" to icon)
        }.sortedWith { a, b -> collator.compare(a["label"], b["label"]) }
}

internal fun MainActivity.registerAppRouting(messenger: BinaryMessenger) {
    val context = applicationContext
    MethodChannel(messenger, "freevpn/app_routing", io.flutter.plugin.common.StandardMethodCodec.INSTANCE,
        messenger.makeBackgroundTaskQueue()).setMethodCallHandler { call, result ->
        try {
            when (call.method) {
                "read" -> result.success(AppRouting.load(context).values())
                "apps" -> result.success(launcherApps(context))
                "active" -> {
                    val (blocked, allowed) = AppRouting.load(context).active(context)
                    result.success(mapOf("blocked" to blocked, "allowed" to allowed))
                }
                "save" -> {
                    AppRouting.save(context, AppRouting(requireNotNull(call.argument<String>("mode")),
                        requireNotNull(call.argument<List<String>>("bypass")).toSet(),
                        requireNotNull(call.argument<List<String>>("only")).toSet()))
                    result.success(null)
                }
                else -> result.notImplemented()
            }
        } catch (e: Exception) {
            result.error(if (e.message == "NO_SELECTED_APPS") "NO_SELECTED_APPS" else "APP_ROUTING", null, null)
        }
    }
}
