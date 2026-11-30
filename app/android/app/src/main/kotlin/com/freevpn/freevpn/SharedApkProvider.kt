package com.freevpn.freevpn

import android.content.ContentProvider
import android.content.ContentValues
import android.content.Context
import android.database.Cursor
import android.database.MatrixCursor
import android.net.Uri
import android.os.ParcelFileDescriptor
import android.provider.OpenableColumns
import java.io.File
import java.io.FileNotFoundException

/** Exposes only this install's standalone APK, using a temporary read grant. */
class SharedApkProvider : ContentProvider() {
    companion object {
        const val MIME = "application/vnd.android.package-archive"

        fun uri(ctx: Context): Uri {
            val version = ctx.packageManager.getPackageInfo(ctx.packageName, 0).versionName
            return Uri.Builder().scheme("content").authority("${ctx.packageName}.share")
                .appendPath("ParsashonamVPN-$version.apk").build()
        }
    }

    override fun onCreate() = true

    private fun apk(uri: Uri): File {
        val ctx = requireNotNull(context)
        if (uri != Companion.uri(ctx) || !ctx.applicationInfo.splitSourceDirs.isNullOrEmpty()) {
            throw FileNotFoundException()
        }
        return File(ctx.applicationInfo.sourceDir)
    }

    override fun getType(uri: Uri): String {
        apk(uri)
        return MIME
    }

    override fun query(uri: Uri, projection: Array<out String>?, selection: String?,
                       selectionArgs: Array<out String>?, sortOrder: String?): Cursor {
        val file = apk(uri)
        val columns = projection ?: arrayOf(OpenableColumns.DISPLAY_NAME, OpenableColumns.SIZE)
        return MatrixCursor(columns).apply {
            val row = newRow()
            for (column in columns) row.add(when (column) {
                OpenableColumns.DISPLAY_NAME -> uri.lastPathSegment
                OpenableColumns.SIZE -> file.length()
                else -> null
            })
        }
    }

    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor {
        if (mode != "r") throw FileNotFoundException()
        return ParcelFileDescriptor.open(apk(uri), ParcelFileDescriptor.MODE_READ_ONLY)
    }

    override fun insert(uri: Uri, values: ContentValues?): Uri? = throw UnsupportedOperationException()
    override fun update(uri: Uri, values: ContentValues?, selection: String?, args: Array<out String>?): Int =
        throw UnsupportedOperationException()
    override fun delete(uri: Uri, selection: String?, args: Array<out String>?): Int = throw UnsupportedOperationException()
}
