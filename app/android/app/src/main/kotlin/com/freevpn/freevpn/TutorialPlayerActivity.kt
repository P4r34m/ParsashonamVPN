package com.freevpn.freevpn

import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.graphics.Color
import android.net.Uri
import android.os.Bundle
import android.view.Gravity
import android.view.MenuItem
import android.view.View
import android.widget.FrameLayout
import android.widget.MediaController
import android.widget.ProgressBar
import android.widget.VideoView
import io.flutter.plugin.common.BinaryMessenger
import io.flutter.plugin.common.MethodChannel

fun MainActivity.registerTutorialPlayer(messenger: BinaryMessenger) {
    MethodChannel(messenger, "freevpn/tutorials").setMethodCallHandler { call, result ->
        if (call.method != "play") {
            result.notImplemented()
            return@setMethodCallHandler
        }
        val uri = Uri.parse(call.argument<String>("url").orEmpty())
        if (!uri.scheme.equals("https", ignoreCase = true) || uri.host.isNullOrEmpty() || !uri.userInfo.isNullOrEmpty()) {
            result.error("INVALID_VIDEO", null, null)
            return@setMethodCallHandler
        }
        startActivity(Intent(this, TutorialPlayerActivity::class.java).apply {
            data = uri
            putExtra("title", call.argument<String>("title"))
            putExtra("error", call.argument<String>("error"))
            putExtra("retry", call.argument<String>("retry"))
        })
        result.success(null)
    }
}

class TutorialPlayerActivity : Activity() {
    private lateinit var video: VideoView
    private lateinit var progress: ProgressBar
    private var position = 0
    private var resumePlaying = true
    private var prepared = false
    private var foreground = false

    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        title = intent.getStringExtra("title")
        actionBar?.setDisplayHomeAsUpEnabled(true)
        position = state?.getInt("position") ?: 0
        resumePlaying = state?.getBoolean("playing") ?: true
        video = VideoView(this)
        progress = ProgressBar(this)
        val frame = FrameLayout(this)
        frame.setBackgroundColor(Color.BLACK)
        frame.addView(video, FrameLayout.LayoutParams(-1, -2, Gravity.CENTER))
        frame.addView(progress, FrameLayout.LayoutParams(-2, -2, Gravity.CENTER))
        setContentView(frame)

        val controls = MediaController(this)
        controls.setAnchorView(video)
        video.setMediaController(controls)
        video.setOnPreparedListener {
            prepared = true
            progress.visibility = View.GONE
            if (position > 0) video.seekTo(position)
            if (foreground && resumePlaying) video.start()
            if (foreground) controls.show(2500)
        }
        video.setOnErrorListener { _, _, _ ->
            prepared = false
            progress.visibility = View.GONE
            if (!isFinishing && !isDestroyed) {
                AlertDialog.Builder(this)
                    .setMessage(intent.getStringExtra("error"))
                    .setPositiveButton(intent.getStringExtra("retry")) { _, _ -> loadVideo() }
                    .setNegativeButton(android.R.string.cancel) { _, _ -> finish() }
                    .setOnCancelListener { finish() }.show()
            }
            true
        }
        loadVideo()
    }

    private fun loadVideo() {
        prepared = false
        progress.visibility = View.VISIBLE
        video.setVideoURI(intent.data)
    }

    override fun onResume() {
        super.onResume()
        foreground = true
        if (prepared && resumePlaying) video.start()
    }

    override fun onPause() {
        foreground = false
        if (prepared) {
            position = video.currentPosition
            resumePlaying = video.isPlaying
            video.pause()
        }
        super.onPause()
    }

    override fun onSaveInstanceState(out: Bundle) {
        super.onSaveInstanceState(out)
        out.putInt("position", if (prepared) video.currentPosition else position)
        out.putBoolean("playing", if (foreground && prepared) video.isPlaying else resumePlaying)
    }

    override fun onDestroy() {
        video.stopPlayback()
        super.onDestroy()
    }

    override fun onOptionsItemSelected(item: MenuItem): Boolean {
        if (item.itemId == android.R.id.home) {
            finish()
            return true
        }
        return super.onOptionsItemSelected(item)
    }
}
