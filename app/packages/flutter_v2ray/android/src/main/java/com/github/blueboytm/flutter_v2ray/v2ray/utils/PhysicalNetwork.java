package com.github.blueboytm.flutter_v2ray.v2ray.utils;

import android.content.Context;
import android.net.ConnectivityManager;
import android.net.LinkProperties;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.net.NetworkRequest;
import android.os.ParcelFileDescriptor;
import android.os.SystemClock;

import java.io.IOException;
import java.net.DatagramSocket;
import java.net.InetAddress;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.net.NetworkInterface;
import java.util.Collections;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;
import java.util.ArrayList;
import java.util.List;

public final class PhysicalNetwork {
    private PhysicalNetwork() {}
    private static volatile Network lastWorking;
    private static final android.os.Handler handler = new android.os.Handler(android.os.Looper.getMainLooper());
    private static Runnable releaseWarmRoute;

    public static void markWorking(Network network) {
        lastWorking = network;
    }

    /** Null means the system default is already direct. */
    public static Network forProbe(Context context) throws IOException {
        List<Network> networks = candidates(context);
        if (networks == null) return null;
        if (networks.isEmpty()) throw new IOException("No direct network available");
        return networks.get(0);
    }

    /** Null indicates an ordinary default network. An empty list means a VPN
     * is active but Android has exposed no unrestricted physical network. */
    public static List<Network> candidates(Context context) throws IOException {
        ConnectivityManager cm = (ConnectivityManager) context.getSystemService(Context.CONNECTIVITY_SERVICE);
        Network active = cm.getActiveNetwork();
        NetworkCapabilities current = cm.getNetworkCapabilities(active);
        if (current != null && current.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)
                && !current.hasTransport(NetworkCapabilities.TRANSPORT_VPN)) return null;
        List<Network> result = new ArrayList<>();
        java.util.Map<Network, Integer> scores = new java.util.HashMap<>();
        Network preferred = lastWorking;
        List<Network> visible = new ArrayList<>(java.util.Arrays.asList(cm.getAllNetworks()));
        if (preferred != null && !visible.contains(preferred)) visible.add(preferred);
        for (Network network : visible) {
            NetworkCapabilities caps = cm.getNetworkCapabilities(network);
            if (caps == null || caps.hasTransport(NetworkCapabilities.TRANSPORT_VPN)
                    || !caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)
                    || !caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_RESTRICTED)
                    || !caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)) continue;
            int score = caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED) ? 2 : 0;
            if (!caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)) score++;
            if (network.equals(preferred)) score += 4;
            scores.put(network, score);
            result.add(network);
        }
        java.util.Collections.sort(result, (a, b) -> Integer.compare(scores.get(b), scores.get(a)));
        return result;
    }

    /** Keep an OS-granted physical route alive for the duration of a request.
     * Ordinary probes keep the default dialer when no VPN is active. */
    public static final class Routes implements AutoCloseable {
        public final List<Network> networks;
        private final ConnectivityManager manager;
        private ConnectivityManager.NetworkCallback callback;

        private Routes(List<Network> networks, ConnectivityManager manager,
                       ConnectivityManager.NetworkCallback callback) {
            this.networks = networks;
            this.manager = manager;
            this.callback = callback;
        }

        /** Keep an explicitly requested radio online between startup API calls and delay tests. */
        public void keepForStartup() {
            if (callback == null) return;
            synchronized (PhysicalNetwork.class) {
                if (releaseWarmRoute != null) {
                    handler.removeCallbacks(releaseWarmRoute);
                    releaseWarmRoute.run();
                }
                ConnectivityManager.NetworkCallback held = callback;
                callback = null;
                releaseWarmRoute = new Runnable() {
                    @Override public void run() {
                        synchronized (PhysicalNetwork.class) {
                            if (releaseWarmRoute != this) return;
                            releaseWarmRoute = null;
                            manager.unregisterNetworkCallback(held);
                        }
                    }
                };
                handler.postDelayed(releaseWarmRoute, 30000);
            }
        }

        @Override public void close() {
            if (callback != null) manager.unregisterNetworkCallback(callback);
        }
    }

    public static Routes acquire(Context context, boolean bindDefault) throws IOException {
        List<Network> networks = candidates(context);
        ConnectivityManager cm = (ConnectivityManager) context.getSystemService(Context.CONNECTIVITY_SERVICE);
        if (networks == null && bindDefault) {
            Network active = cm.getActiveNetwork();
            NetworkCapabilities caps = cm.getNetworkCapabilities(active);
            if (caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)) {
                networks = Collections.singletonList(active);
            } else {
                networks = Collections.emptyList();
            }
        }
        if (networks == null || !networks.isEmpty()) return new Routes(networks, cm, null);

        try {
            return requestTransport(context, NetworkCapabilities.TRANSPORT_CELLULAR, 3500);
        } catch (IOException unavailable) {
            return requestTransport(context, NetworkCapabilities.TRANSPORT_WIFI, 3500);
        }
    }

    /** Explicitly request a transport: passive enumeration can show a dormant
     * bearer even when Android can bring up a different usable one on demand. */
    public static Routes requestTransport(Context context, int transport, long waitMs) throws IOException {
        ConnectivityManager cm = (ConnectivityManager) context.getSystemService(Context.CONNECTIVITY_SERVICE);
        CountDownLatch ready = new CountDownLatch(1);
        Network[] selected = new Network[1];
        ConnectivityManager.NetworkCallback callback = new ConnectivityManager.NetworkCallback() {
            @Override public void onUnavailable() { ready.countDown(); }
            @Override public void onAvailable(Network network) {
                selected[0] = network;
                ready.countDown();
            }
        };
        NetworkRequest request = new NetworkRequest.Builder()
                .addTransportType(transport)
                .addCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
                .addCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)
                .addCapability(NetworkCapabilities.NET_CAPABILITY_NOT_RESTRICTED).build();
        cm.requestNetwork(request, callback);
        boolean acquired = false;
        try {
            if (!ready.await(waitMs, TimeUnit.MILLISECONDS) || selected[0] == null) throw new IOException("No physical network");
            acquired = true;
            return new Routes(Collections.singletonList(selected[0]), cm, callback);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            throw new IOException("Physical network request interrupted", e);
        } finally {
            if (!acquired) cm.unregisterNetworkCallback(callback);
        }
    }

    public static void checkLocalAddress(Context context, Network network, InetAddress local) throws IOException {
        ConnectivityManager cm = (ConnectivityManager) context.getSystemService(Context.CONNECTIVITY_SERVICE);
        LinkProperties links = cm.getLinkProperties(network);
        if (links != null) {
            for (android.net.LinkAddress address : links.getLinkAddresses()) {
                if (address.getAddress().equals(local)) return;
            }
            // IPv4 addresses on an IPv6-only cellular connection live on the
            // stacked CLAT interface and may be absent from getLinkAddresses().
            String base = links.getInterfaceName();
            NetworkInterface iface = NetworkInterface.getByInetAddress(local);
            if (base != null && iface != null &&
                    (base.equals(iface.getName()) || ("v4-" + base).equals(iface.getName()))) return;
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
