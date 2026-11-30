package com.freevpn.freevpn

import android.content.Context
import android.net.Network
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.SystemClock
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

private fun requestOnNetwork(app: Context, network: Network?, call: MethodCall,
                             beforeSend: () -> Unit): Map<String, Any> {
    val pins = call.argument<List<String>>("pins").orEmpty()
    val builderForRoute = baseClient.newBuilder()
    if (network != null) {
        builderForRoute.dns(object : Dns {
            override fun lookup(hostname: String) = network.getAllByName(hostname).toList()
        }).socketFactory(network.socketFactory)
    }
    var dispatched = false
    val client = builderForRoute
        .connectTimeout(call.argument<Int>("connectTimeout")!!.toLong(), TimeUnit.MILLISECONDS)
        .readTimeout(call.argument<Int>("receiveTimeout")!!.toLong(), TimeUnit.MILLISECONDS)
        .callTimeout(24, TimeUnit.SECONDS)
        .addNetworkInterceptor { chain ->
            val connection = checkNotNull(chain.connection())
            if (network != null) PhysicalNetwork.checkLocalAddress(app, network, connection.socket().localAddress)
            if (pins.isNotEmpty()) {
                val cert = connection.handshake()?.peerCertificates?.firstOrNull()
                    ?: throw SSLPeerUnverifiedException("Certificate missing")
                val digest = MessageDigest.getInstance("SHA-256").digest(cert.encoded)
                if (Base64.encodeToString(digest, Base64.NO_WRAP) !in pins)
                    throw SSLPeerUnverifiedException("Certificate pin mismatch")
            }
            if (dispatched) throw java.net.ProtocolException("Request already dispatched")
            beforeSend()
            dispatched = true
            chain.proceed(chain.request())
        }.build()
    val builder = Request.Builder().url(call.argument<String>("url")!!)
    for ((name, value) in call.argument<Map<String, String>>("headers").orEmpty())
        builder.header(name, value)
    val body = call.argument<ByteArray>("body")?.toRequestBody()
    val request = builder.method(call.argument<String>("method")!!, body).build()
    client.newCall(request).execute().use { response ->
        if (network != null) PhysicalNetwork.markWorking(network)
        val cm = app.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
        val caps = network?.let { cm.getNetworkCapabilities(it) }
        val transport = when {
            network == null -> "system"
            caps?.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR) == true -> "mobile"
            caps?.hasTransport(NetworkCapabilities.TRANSPORT_WIFI) == true -> "wifi"
            else -> "physical"
        }
        return mapOf("route" to transport, "status" to response.code, "headers" to response.headers.toMultimap(),
            "body" to (response.body?.bytes() ?: ByteArray(0)))
    }
}

// Scope the short cooldown to the active VPN. Settings, configs and quota
// share it so startup doesn't wait for the same unavailable radio three times.
private data class BlockedRoute(val vpn: Network, val until: Long)
@Volatile private var lastBlocked: BlockedRoute? = null

private fun directRequest(app: Context, call: MethodCall): Map<String, Any> {
    val cm = app.getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
    val vpn = cm.activeNetwork?.takeIf {
        cm.getNetworkCapabilities(it)?.hasTransport(NetworkCapabilities.TRANSPORT_VPN) == true
    }
    if (vpn != null && lastBlocked?.let { it.vpn == vpn && SystemClock.elapsedRealtime() < it.until } == true) {
        return requestOnNetwork(app, null, call) {}
    }
    val candidates = PhysicalNetwork.candidates(app)
    val direct = candidates ?: listOfNotNull(cm.activeNetwork).filter {
        cm.getNetworkCapabilities(it)?.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN) == true
    }
    var sent = false
    fun attempt(network: Network): Map<String, Any>? {
        return try {
            requestOnNetwork(app, network, call) {
                if (sent) throw java.net.ProtocolException("Request already dispatched")
                sent = true
            }
        } catch (e: IOException) {
            if (sent || e is SSLException) throw e
            null
        } catch (e: SecurityException) {
            if (sent) throw e
            null
        }
    }
    for (network in direct) attempt(network)?.let { return it }
    if (candidates != null || direct.isEmpty()) {
        val deadline = SystemClock.elapsedRealtime() + 4000
        for (transport in listOf(NetworkCapabilities.TRANSPORT_CELLULAR, NetworkCapabilities.TRANSPORT_WIFI)) {
            if (direct.any { cm.getNetworkCapabilities(it)?.hasTransport(transport) == true }) continue
            val remaining = deadline - SystemClock.elapsedRealtime()
            if (remaining <= 0) break
            val routes = try {
                PhysicalNetwork.requestTransport(app, transport, minOf(remaining, 2000))
            } catch (e: SecurityException) {
                continue
            } catch (e: IOException) {
                continue
            }
            routes.use { lease ->
                val response = attempt(lease.networks.first())
                if (response != null) {
                    lease.keepForStartup()
                    return response
                }
            }
        }
    }
    // Only the app's control API may use Android's default route. No HTTP
    // bytes have been dispatched, and certificate errors never reach here.
    if (vpn != null) lastBlocked = BlockedRoute(vpn, SystemClock.elapsedRealtime() + 30000)
    return requestOnNetwork(app, null, call) {}
}

fun Context.registerDirectApi(messenger: BinaryMessenger) {
    val app = applicationContext
    val queue = messenger.makeBackgroundTaskQueue(BinaryMessenger.TaskQueueOptions().setIsSerial(false))
    MethodChannel(messenger, "freevpn/direct_api", StandardMethodCodec.INSTANCE, queue)
        .setMethodCallHandler { call, result ->
            try {
                when (call.method) {
                    "request" -> result.success(directRequest(app, call))
                    else -> result.notImplemented()
                }
            } catch (e: Exception) {
                result.error("DIRECT_NETWORK", e.javaClass.simpleName, null)
            }
        }
}
