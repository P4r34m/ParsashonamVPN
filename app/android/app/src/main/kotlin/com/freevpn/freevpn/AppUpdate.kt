package com.freevpn.freevpn

import android.content.ClipData
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.content.FileProvider
import androidx.core.content.pm.PackageInfoCompat
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import java.io.File

internal fun MainActivity.registerAppUpdate(messenger: BinaryMessenger) {
    val updates = File(cacheDir, "app-update")
    val apk = File(updates, "update.apk")
    MethodChannel(messenger, "freevpn/app_update").setMethodCallHandler { call, result ->
        try {
            when (call.method) {
                "shareApk", "shareLink", "shareReport" -> {
                    val send = Intent(Intent.ACTION_SEND)
                    if (call.method == "shareApk") {
                        if (!applicationInfo.splitSourceDirs.isNullOrEmpty()) {
                            result.error("SPLIT_INSTALL", null, null)
                            return@setMethodCallHandler
                        }
                        val uri = SharedApkProvider.uri(this)
                        send.type = SharedApkProvider.MIME
                        send.putExtra(Intent.EXTRA_STREAM, uri)
                        send.clipData = ClipData.newRawUri("APK", uri)
                        send.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                    } else if (call.method == "shareReport") {
                        send.type = "text/plain"
                        send.putExtra(Intent.EXTRA_TEXT, requireNotNull(call.argument<String>("text")))
                    } else {
                        val url = Uri.parse(requireNotNull(call.argument<String>("url")))
                        require(url.scheme == "https" && !url.host.isNullOrEmpty() && url.userInfo.isNullOrEmpty())
                        send.type = "text/plain"
                        send.putExtra(Intent.EXTRA_TEXT, url.toString())
                    }
                    startActivity(Intent.createChooser(send, null))
                    result.success(null)
                }
                "version" -> result.success(packageManager.getPackageInfo(packageName, 0).versionName)
                "downloadPath" -> {
                    check(updates.isDirectory || updates.mkdirs())
                    result.success(apk.path)
                }
                "install" -> {
                    val candidate = packageManager.getPackageArchiveInfo(apk.path, 0)
                    val installed = packageManager.getPackageInfo(packageName, 0)
                    require(candidate != null && candidate.packageName == packageName &&
                        PackageInfoCompat.getLongVersionCode(candidate) >
                        PackageInfoCompat.getLongVersionCode(installed))
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O &&
                        !packageManager.canRequestPackageInstalls()) {
                        startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                            Uri.parse("package:$packageName")))
                        result.success(false)
                    } else {
                        val uri = FileProvider.getUriForFile(this, "$packageName.updates", apk)
                        startActivity(Intent(Intent.ACTION_VIEW)
                            .setDataAndType(uri, "application/vnd.android.package-archive")
                            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION))
                        result.success(true)
                    }
                }
                else -> result.notImplemented()
            }
        } catch (e: Exception) {
            result.error("APP_UPDATE", e.message, null)
        }
    }
}
