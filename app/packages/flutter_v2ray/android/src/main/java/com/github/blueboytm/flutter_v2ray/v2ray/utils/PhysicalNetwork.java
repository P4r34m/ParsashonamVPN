package com.github.blueboytm.flutter_v2ray.v2ray.utils;

import android.content.Context;
import android.net.ConnectivityManager;
import android.net.LinkProperties;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.os.ParcelFileDescriptor;
import android.os.SystemClock;

import java.io.IOException;
import java.net.DatagramSocket;
import java.net.InetAddress;
import java.net.InetSocketAddress;
import java.net.Socket;

public final class PhysicalNetwork {
    private PhysicalNetwork() {}

    /** Null means the system default is already direct. */
    public static Network forProbe(Context context) throws IOException {
        ConnectivityManager cm = (ConnectivityManager) context.getSystemService(Context.CONNECTIVITY_SERVICE);
        Network active = cm.getActiveNetwork();
        NetworkCapabilities current = cm.getNetworkCapabilities(active);
        if (current == null) throw new IOException("No default network");
        if (!current.hasTransport(NetworkCapabilities.TRANSPORT_VPN)) return null;
        Network best = null;
        int bestScore = -1;
        for (Network network : cm.getAllNetworks()) {
            NetworkCapabilities caps = cm.getNetworkCapabilities(network);
            if (caps == null || !caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)
                    || !caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)) continue;
            int score = caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED) ? 2 : 0;
            if (!caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)) score++;
            if (score > bestScore) {
                bestScore = score;
                best = network;
            }
        }
        if (best == null) throw new IOException("No direct network available");
        return best;
    }

    private static void checkLocalAddress(Context context, Network network, InetAddress local) throws IOException {
        ConnectivityManager cm = (ConnectivityManager) context.getSystemService(Context.CONNECTIVITY_SERVICE);
        LinkProperties links = cm.getLinkProperties(network);
        if (links != null) {
            for (android.net.LinkAddress address : links.getLinkAddresses()) {
                if (address.getAddress().equals(local)) return;
            }
        }
        throw new IOException("Socket is not using the selected network");
    }

    public static long openSocket(Context context, Network network, String transport, String host,
                                  long port) throws IOException {
        long deadline = SystemClock.elapsedRealtime() + 10000;
        InetAddress[] addresses = network.getAllByName(host);
        IOException failure = new IOException("No usable address");
        for (int i = 0; i < addresses.length; i++) {
            InetSocketAddress peer = new InetSocketAddress(addresses[i], (int) port);
            try {
                if ("udp".equals(transport)) {
                    try (DatagramSocket socket = new DatagramSocket(null)) {
                        network.bindSocket(socket);
                        socket.connect(peer);
                        checkLocalAddress(context, network, socket.getLocalAddress());
                        try (ParcelFileDescriptor fd = ParcelFileDescriptor.fromDatagramSocket(socket)) {
                            return fd.dup().detachFd();
                        }
                    }
                }
                if (!"tcp".equals(transport)) throw new IOException("Unsupported transport");
                long remaining = deadline - SystemClock.elapsedRealtime();
                if (remaining <= 0) break;
                try (Socket socket = network.getSocketFactory().createSocket()) {
                    socket.connect(peer, (int) Math.max(1, remaining / (addresses.length - i)));
                    checkLocalAddress(context, network, socket.getLocalAddress());
                    try (ParcelFileDescriptor fd = ParcelFileDescriptor.fromSocket(socket)) {
                        return fd.dup().detachFd();
                    }
                }
            } catch (IOException e) {
                failure = e;
            }
        }
        throw failure;
    }
}
