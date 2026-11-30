package com.github.blueboytm.flutter_v2ray.v2ray.utils;

import android.content.Context;
import android.util.AtomicFile;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.text.SimpleDateFormat;
import java.io.RandomAccessFile;
import java.nio.channels.FileLock;
import java.text.ParsePosition;
import java.util.ArrayList;
import java.util.Date;
import java.util.concurrent.TimeUnit;
import java.util.Locale;

/** App-private diagnostic events, shared between the service and the report screen. */
public final class TunnelEvents {
    private TunnelEvents() {}

    public enum Event {
        START_REQUEST, FOREGROUND_READY, CORE_START_FAILED, CORE_SHUTDOWN,
        TUN_UNAVAILABLE, TUN_START_FAILED, TUN_READY, TUN_HELPER_FAILED,
        STOP_REQUEST, ANDROID_REVOKED
    }

    private static AtomicFile file(Context context) {
        return new AtomicFile(new File(context.getNoBackupFilesDir(), "tunnel-events"));
    }

    public static String read(Context context) {
        return update(context, null);
    }

    public static void record(Context context, Event event) {
        update(context, event);
    }

    public static boolean isRecent(String line, long now) {
        int end = line.indexOf("  ");
        if (end < 0) return false;
        SimpleDateFormat format = timestampFormat();
        ParsePosition position = new ParsePosition(0);
        Date date = format.parse(line.substring(0, end), position);
        return date != null && position.getIndex() == end && date.getTime() <= now
                && date.getTime() > now - TimeUnit.DAYS.toMillis(1);
    }

    private static SimpleDateFormat timestampFormat() {
        SimpleDateFormat format = new SimpleDateFormat("yyyy-MM-dd HH:mm:ss 'UTC'XXX", Locale.US);
        format.setLenient(false);
        return format;
    }

    private static synchronized String update(Context context, Event event) {
        AtomicFile file = file(context);
        File mutex = new File(context.getNoBackupFilesDir(), "tunnel-events.lock");
        try (RandomAccessFile lockFile = new RandomAccessFile(mutex, "rw");
             FileLock ignored = lockFile.getChannel().lock()) {
            String old;
            try {
                old = new String(file.readFully(), StandardCharsets.UTF_8);
            } catch (java.io.FileNotFoundException missing) {
                old = "";
            }
            long now = System.currentTimeMillis();
            ArrayList<String> lines = new ArrayList<>();
            for (String line : old.split("\n")) {
                if (isRecent(line, now)) lines.add(line);
            }
            if (event != null) {
                lines.add(timestampFormat().format(new Date(now)) + "  tunnel-service " + event.name());
            }
            String text = android.text.TextUtils.join("\n", lines.subList(Math.max(0, lines.size() - 16), lines.size()));
            if (!text.equals(old)) {
                if (text.isEmpty()) file.delete();
                else {
                    FileOutputStream stream = file.startWrite();
                    try {
                        stream.write(text.getBytes(StandardCharsets.UTF_8));
                        file.finishWrite(stream);
                    } catch (IOException error) {
                        file.failWrite(stream);
                        throw error;
                    }
                }
            }
            return text;
        } catch (IOException ignored) {
            return "";
        }
    }
}
