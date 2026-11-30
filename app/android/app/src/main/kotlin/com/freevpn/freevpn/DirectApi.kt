package com.freevpn.freevpn

import android.content.Context
import android.net.Network
import com.freevpn.freevpn.tile.TileStore
import android.util.Base64
import com.github.blueboytm.flutter_v2ray.v2ray.utils.PhysicalNetwork
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel
import io.flutter.plugin.common.StandardMethodCodec
import java.io.IOException
import java.net.HttpURLConnection
import java.net.Proxy
import java.net.URL
import java.security.MessageDigest
import javax.net.ssl.HttpsURLConnection

/** Only the app backend uses this channel. The APK downloader and ads use normal routing. */
fun Context.registerDirectApi(messenger: BinaryMessenger) {
    val app = applicationContext
    val queue = messenger.makeBackgroundTaskQueue(BinaryMessenger.TaskQueueOptions().setIsSerial(false))
    MethodChannel(messenger, "freevpn/direct_api", StandardMethodCodec.INSTANCE, queue)
        .setMethodCallHandler { call, result ->
            try {
                when (call.method) {
                    "network" -> {
                        // Inspect our running service without requesting or changing the system VPN grant.
                        val network = if (TileStore.isTunnelServiceRunning(app)) null else PhysicalNetwork.forProbe(app)
                        result.success(network?.networkHandle)
                    }
                    "request" -> {
                        val network = Network.fromNetworkHandle(call.argument<Long>("network")!!)
                        if (PhysicalNetwork.forProbe(app) != network) throw IOException("Direct network changed")
                        val connection = network.openConnection(URL(call.argument<String>("url")), Proxy.NO_PROXY) as HttpURLConnection
                        try {
                            connection.instanceFollowRedirects = false
                            connection.useCaches = false
                            connection.requestMethod = call.argument<String>("method")!!
                            connection.connectTimeout = call.argument<Int>("connectTimeout")!!
                            connection.readTimeout = call.argument<Int>("receiveTimeout")!!
                            val headers = call.argument<Map<String, String>>("headers").orEmpty()
                            for ((key, value) in headers) connection.setRequestProperty(key, value)
                            val data = call.argument<ByteArray>("body")
                            if (data != null) {
                                connection.doOutput = true
                                connection.setFixedLengthStreamingMode(data.size)
                            }
                            connection.connect()
                            val pins = call.argument<List<String>>("pins").orEmpty()
                            if (pins.isNotEmpty()) {
                                val cert = (connection as HttpsURLConnection).serverCertificates.first()
                                val digest = MessageDigest.getInstance("SHA-256").digest(cert.encoded)
                                if (Base64.encodeToString(digest, Base64.NO_WRAP) !in pins)
                                    throw javax.net.ssl.SSLPeerUnverifiedException("Certificate pin mismatch")
                            }
                            if (data != null) connection.outputStream.use { it.write(data) }
                            val status = connection.responseCode
                            val stream = if (status >= 400) connection.errorStream else connection.inputStream
                            result.success(mapOf(
                                "status" to status,
                                "headers" to connection.headerFields.filterKeys { it != null },
                                "body" to (stream?.use { it.readBytes() } ?: ByteArray(0))
                            ))
                        } finally {
                            connection.disconnect()
                        }
                    }
                    else -> result.notImplemented()
                }
            } catch (e: Exception) {
                result.error("DIRECT_NETWORK", e.javaClass.simpleName, null)
            }
        }
}
