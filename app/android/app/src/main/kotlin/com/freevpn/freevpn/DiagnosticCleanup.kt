package com.freevpn.freevpn

import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.ComponentName
import android.content.Context
import com.github.blueboytm.flutter_v2ray.v2ray.utils.TunnelEvents
import com.it_nomads.fluttersecurestorage.FlutterSecureStorage
import org.json.JSONArray
import java.util.concurrent.TimeUnit

internal object SupportEvents {
    // Use the same default encrypted store and key as previous Flutter builds.
    @Synchronized
    fun update(context: Context, replacement: String? = null): String {
        val storage = FlutterSecureStorage(context, emptyMap())
        val key = storage.addPrefixToKey("support_events_v1")
        val old = replacement ?: storage.read(key) ?: return "[]"
        val rows = runCatching { JSONArray(old) }.getOrElse { JSONArray() }
        val recent = JSONArray()
        val now = System.currentTimeMillis()
        for (i in 0 until rows.length()) {
            val line = rows.opt(i) as? String ?: continue
            if (TunnelEvents.isRecent(line, now)) recent.put(line)
        }
        val value = recent.toString()
        if (recent.length() == 0) storage.delete(key)
        else if (replacement != null || rows.length() != recent.length()) storage.write(key, value)
        return value
    }
}

class DiagnosticCleanup : JobService() {
    override fun onStartJob(params: JobParameters): Boolean {
        Thread {
            val done = runCatching {
                TunnelEvents.read(this)
                SupportEvents.update(this)
            }.isSuccess
            jobFinished(params, !done)
        }.start()
        return true
    }

    override fun onStopJob(params: JobParameters) = true

    companion object {
        private const val ID = 24100

        fun schedule(context: Context) {
            val jobs = context.getSystemService(JobScheduler::class.java)
            if (jobs.allPendingJobs.any { it.id == ID }) return
            jobs.schedule(JobInfo.Builder(ID, ComponentName(context, DiagnosticCleanup::class.java))
                .setPeriodic(TimeUnit.DAYS.toMillis(1)).setPersisted(true).build())
        }
    }
}
