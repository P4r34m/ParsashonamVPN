package com.freevpn.freevpn

import android.content.Context
import android.net.Network
import android.util.Base64
import com.github.blueboytm.flutter_v2ray.v2ray.utils.PhysicalNetwork
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import io.flutter.plugin.common.StandardMethodCodec
import okhttp3.Dns
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import java.io.IOException
import java.net.Proxy
import java.security.MessageDigest
import java.util.concurrent.TimeUnit
import javax.net.ssl.SSLException
import javax.net.ssl.SSLPeerUnverifiedException

private val baseClient = OkHttpClient.Builder().proxy(Proxy.NO_PROXY)
    .followRedirects(false).followSslRedirects(false).retryOnConnectionFailure(true).build()

private fun requestOnNetwork(app: Context, network: Network, call: MethodCall,
                             beforeSend: () -> Unit): Map<String, Any> {
    val pins = call.argument<List<String>>("pins").orEmpty()
    val client = baseClient.newBuilder()
        .dns(object : Dns {
            override fun lookup(hostname: String) = network.getAllByName(hostname).toList()
        })
        .socketFactory(network.socketFactory)
        .connectTimeout(call.argument<Int>("connectTimeout")!!.toLong(), TimeUnit.MILLISECONDS)
        .readTimeout(call.argument<Int>("receiveTimeout")!!.toLong(), TimeUnit.MILLISECONDS)
        .callTimeout(24, TimeUnit.SECONDS)
        .addNetworkInterceptor { chain ->
            val connection = checkNotNull(chain.connection())
            PhysicalNetwork.checkLocalAddress(app, network, connection.socket().localAddress)
            if (pins.isNotEmpty()) {
                val cert = connection.handshake()?.peerCertificates?.firstOrNull()
                    ?: throw SSLPeerUnverifiedException("Certificate missing")
                val digest = MessageDigest.getInstance("SHA-256").digest(cert.encoded)
                if (Base64.encodeToString(digest, Base64.NO_WRAP) !in pins)
                    throw SSLPeerUnverifiedException("Certificate pin mismatch")
            }
            beforeSend()
            chain.proceed(chain.request())
        }.build()
    val builder = Request.Builder().url(call.argument<String>("url")!!)
    for ((name, value) in call.argument<Map<String, String>>("headers").orEmpty())
        builder.header(name, value)
    val body = call.argument<ByteArray>("body")?.toRequestBody()
    val request = builder.method(call.argument<String>("method")!!, body).build()
    client.newCall(request).execute().use { response ->
        PhysicalNetwork.markWorking(network)
        return mapOf("status" to response.code, "headers" to response.headers.toMultimap(),
            "body" to (response.body?.bytes() ?: ByteArray(0)))
    }
}

fun Context.registerDirectApi(messenger: BinaryMessenger) {
    val app = applicationContext
    val queue = messenger.makeBackgroundTaskQueue(BinaryMessenger.TaskQueueOptions().setIsSerial(false))
    MethodChannel(messenger, "freevpn/direct_api", StandardMethodCodec.INSTANCE, queue)
        .setMethodCallHandler { call, result ->
            try {
                when (call.method) {
                    "request" -> PhysicalNetwork.acquire(app, true).use { routes ->
                        var lastFailure = IOException("Direct network unavailable")
                        var sent = false
                        for (network in routes.networks) {
                            try {
                                val response = requestOnNetwork(app, network, call) {
                                    if (sent) throw java.net.ProtocolException("Request already dispatched")
                                    sent = true
                                }
                                result.success(response)
                                return@setMethodCallHandler
                            } catch (e: IOException) {
                                if (sent || e is SSLException) throw e
                                lastFailure = e
                            }
                        }
                        throw lastFailure
                    }
                    else -> result.notImplemented()
                }
            } catch (e: Exception) {
                result.error("DIRECT_NETWORK", e.javaClass.simpleName, null)
            }
        }
}
