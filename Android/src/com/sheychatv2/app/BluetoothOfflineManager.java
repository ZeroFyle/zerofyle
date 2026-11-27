package com.sheychatv2.app;

import android.Manifest;
import android.app.Activity;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothClass;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothServerSocket;
import android.bluetooth.BluetoothSocket;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.pm.PackageManager;
import android.os.Build;
import android.os.Handler;
import android.os.Looper;

import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.BufferedWriter;
import java.io.InputStreamReader;
import java.io.OutputStreamWriter;
import java.lang.reflect.Method;
import java.nio.charset.StandardCharsets;
import java.text.SimpleDateFormat;
import java.util.ArrayList;
import java.util.Date;
import java.util.HashSet;
import java.util.List;
import java.util.Locale;
import java.util.Set;
import java.util.UUID;

public class BluetoothOfflineManager {

    public static final String SERVICE_NAME = "ZeroFyleOfflineChat";
    public static final UUID ZERO_FYLE_UUID = UUID.fromString("fa87c0d0-afac-11de-8a39-0800200c9a66");

    public interface ConnectionCallback {
        void accept();
        void reject();
    }

    public interface BluetoothOfflineListener {
        void onDeviceDiscovered(BluetoothDevice device, String name, int rssi);
        void onDiscoveryFinished();
        void onIncomingConnectionRequest(BluetoothDevice device, String peerName, ConnectionCallback callback);
        void onConnectionStateChanged(boolean connected, String peerName, String errorMsg);
        void onMessageReceived(String sender, String text, String time, long msgId);
        void onPeerTyping(String sender);
    }

    private final Context context;
    private final BluetoothAdapter bluetoothAdapter;
    private final Handler mainHandler;
    private BluetoothOfflineListener listener;

    private AcceptThread acceptThread;
    private ConnectThread connectThread;
    private ConnectedThread connectedThread;

    private boolean isReceiverRegistered = false;
    private final Set<String> discoveredAddresses = new HashSet<>();
    private String localDisplayName = "ZeroFyle Nutzer";
    private String connectedPeerName = "Unbekannt";
    private boolean isConnected = false;
    private BluetoothDevice connectedDevice = null;

    private final BroadcastReceiver discoveryReceiver = new BroadcastReceiver() {
        @Override
        public void onReceive(Context ctx, Intent intent) {
            String action = intent.getAction();
            if (BluetoothDevice.ACTION_FOUND.equals(action)) {
                BluetoothDevice device = intent.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE);
                short rssi = intent.getShortExtra(BluetoothDevice.EXTRA_RSSI, Short.MIN_VALUE);
                if (device != null) {
                    // STRIKT: Nur ZeroFyle-Geräte, die der Sichtbarkeit zugestimmt haben!
                    if (!isStrictZeroFyleDevice(device)) {
                        return;
                    }
                    String address = device.getAddress();
                    if (address != null && !discoveredAddresses.contains(address)) {
                        discoveredAddresses.add(address);
                        String rawName = "ZeroFyle Nutzer";
                        try {
                            if (hasConnectPermission()) {
                                rawName = device.getName();
                            }
                        } catch (Exception ignored) {}
                        final String cleanName = extractZeroFyleDisplayName(rawName);
                        final int finalRssi = (int) rssi;
                        mainHandler.post(() -> {
                            if (listener != null) {
                                listener.onDeviceDiscovered(device, cleanName, finalRssi);
                            }
                        });
                    }
                }
            } else if (BluetoothAdapter.ACTION_DISCOVERY_FINISHED.equals(action)) {
                mainHandler.post(() -> {
                    if (listener != null) {
                        listener.onDiscoveryFinished();
                    }
                });
            }
        }
    };

    public BluetoothOfflineManager(Context context, BluetoothOfflineListener listener) {
        this.context = context;
        this.listener = listener;
        this.bluetoothAdapter = BluetoothAdapter.getDefaultAdapter();
        this.mainHandler = new Handler(Looper.getMainLooper());
    }

    public void setListener(BluetoothOfflineListener listener) {
        this.listener = listener;
    }

    public void setLocalDisplayName(String name) {
        if (name != null && !name.trim().isEmpty()) {
            this.localDisplayName = name.trim();
        }
    }

    public boolean isBluetoothSupported() {
        return bluetoothAdapter != null;
    }

    public boolean isBluetoothEnabled() {
        return bluetoothAdapter != null && bluetoothAdapter.isEnabled();
    }

    public boolean isConnected() {
        return isConnected && connectedThread != null;
    }

    public String getConnectedPeerName() {
        return connectedPeerName;
    }

    public boolean hasScanPermission() {
        if (Build.VERSION.SDK_INT >= 31) {
            return context.checkSelfPermission(Manifest.permission.BLUETOOTH_SCAN) == PackageManager.PERMISSION_GRANTED;
        }
        return true;
    }

    public boolean hasConnectPermission() {
        if (Build.VERSION.SDK_INT >= 31) {
            return context.checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT) == PackageManager.PERMISSION_GRANTED;
        }
        return true;
    }

    private String originalBluetoothName = null;
    private boolean isConsentGiven = false;

    public void enableZeroFyleVisibility() {
        if (bluetoothAdapter == null || !hasConnectPermission()) return;
        try {
            if (originalBluetoothName == null) {
                originalBluetoothName = bluetoothAdapter.getName();
            }
            isConsentGiven = true;
            String zfName = "ZF:" + localDisplayName;
            bluetoothAdapter.setName(zfName);
        } catch (Exception ignored) {}
    }

    public void disableZeroFyleVisibility() {
        isConsentGiven = false;
        if (bluetoothAdapter == null || !hasConnectPermission()) return;
        try {
            if (originalBluetoothName != null && !originalBluetoothName.isEmpty()) {
                bluetoothAdapter.setName(originalBluetoothName);
                originalBluetoothName = null;
            }
        } catch (Exception ignored) {}
    }

    public boolean isVisibilityConsentActive() {
        return isConsentGiven;
    }

    public boolean isStrictZeroFyleDevice(BluetoothDevice device) {
        if (device == null) return false;

        String name = null;
        try {
            if (hasConnectPermission()) {
                name = device.getName();
            }
        } catch (Exception ignored) {}

        if (name == null || name.trim().isEmpty()) {
            return false;
        }

        String trimName = name.trim();
        // Nur Geräte mit ZeroFyle Kennung anzeigen!
        return trimName.startsWith("ZF:") ||
               trimName.startsWith("ZF ") ||
               trimName.startsWith("[ZF]") ||
               trimName.toLowerCase(Locale.ROOT).contains("zerofyle");
    }

    public static String extractZeroFyleDisplayName(String rawName) {
        if (rawName == null) return "ZeroFyle Nutzer";
        String clean = rawName.replaceFirst("^(?i)ZF[:\\s_\\-]*", "").replaceFirst("^(?i)\\[ZF\\]\\s*", "").trim();
        return clean.isEmpty() ? "ZeroFyle Nutzer" : clean;
    }

    public void unpairDevice(BluetoothDevice device) {
        if (device == null) return;
        try {
            Method method = device.getClass().getMethod("removeBond", (Class<?>[]) null);
            method.invoke(device, (Object[]) null);
        } catch (Exception ignored) {}
    }

    public void unpairAllZeroFyleDevices() {
        if (bluetoothAdapter != null && isBluetoothEnabled() && hasConnectPermission()) {
            try {
                Set<BluetoothDevice> bonded = bluetoothAdapter.getBondedDevices();
                if (bonded != null) {
                    for (BluetoothDevice d : bonded) {
                        if (isStrictZeroFyleDevice(d)) {
                            unpairDevice(d);
                        }
                    }
                }
            } catch (Exception ignored) {}
        }
    }

    public List<BluetoothDevice> getBondedDevices() {
        List<BluetoothDevice> list = new ArrayList<>();
        if (bluetoothAdapter != null && isBluetoothEnabled() && hasConnectPermission()) {
            try {
                Set<BluetoothDevice> bonded = bluetoothAdapter.getBondedDevices();
                if (bonded != null) {
                    for (BluetoothDevice d : bonded) {
                        if (isStrictZeroFyleDevice(d)) {
                            list.add(d);
                        }
                    }
                }
            } catch (Exception ignored) {}
        }
        return list;
    }

    public synchronized void startServerListener() {
        if (!isBluetoothEnabled() || !hasConnectPermission()) return;
        if (isConnected) return;

        if (acceptThread != null) {
            acceptThread.cancel();
            acceptThread = null;
        }
        acceptThread = new AcceptThread();
        acceptThread.start();
    }

    public synchronized void stopServerListener() {
        if (acceptThread != null) {
            acceptThread.cancel();
            acceptThread = null;
        }
    }

    public void startDiscovery() {
        if (!isBluetoothEnabled() || !hasScanPermission()) return;

        discoveredAddresses.clear();
        registerDiscoveryReceiver();

        try {
            if (bluetoothAdapter.isDiscovering()) {
                bluetoothAdapter.cancelDiscovery();
            }
            bluetoothAdapter.startDiscovery();
        } catch (Exception ignored) {}
    }

    public void stopDiscovery() {
        if (bluetoothAdapter != null && hasScanPermission()) {
            try {
                if (bluetoothAdapter.isDiscovering()) {
                    bluetoothAdapter.cancelDiscovery();
                }
            } catch (Exception ignored) {}
        }
    }

    private void registerDiscoveryReceiver() {
        if (!isReceiverRegistered) {
            IntentFilter filter = new IntentFilter();
            filter.addAction(BluetoothDevice.ACTION_FOUND);
            filter.addAction(BluetoothAdapter.ACTION_DISCOVERY_FINISHED);
            context.registerReceiver(discoveryReceiver, filter);
            isReceiverRegistered = true;
        }
    }

    private void unregisterDiscoveryReceiver() {
        if (isReceiverRegistered) {
            try {
                context.unregisterReceiver(discoveryReceiver);
            } catch (Exception ignored) {}
            isReceiverRegistered = false;
        }
    }

    public synchronized void connectToDevice(BluetoothDevice device) {
        if (device == null || !hasConnectPermission()) return;

        stopDiscovery();

        if (connectThread != null) {
            connectThread.cancel();
            connectThread = null;
        }
        if (connectedThread != null) {
            connectedThread.cancel();
            connectedThread = null;
        }

        connectThread = new ConnectThread(device);
        connectThread.start();
    }

    public synchronized void disconnect() {
        isConnected = false;
        if (connectedDevice != null) {
            unpairDevice(connectedDevice);
            connectedDevice = null;
        }
        unpairAllZeroFyleDevices();
        if (connectThread != null) {
            connectThread.cancel();
            connectThread = null;
        }
        if (connectedThread != null) {
            connectedThread.cancel();
            connectedThread = null;
        }
        mainHandler.post(() -> {
            if (listener != null) {
                listener.onConnectionStateChanged(false, null, "Verbindung getrennt");
            }
        });

        // Starte ServerListener wieder neu für nachfolgende Verbindungen
        startServerListener();
    }

    public synchronized boolean sendTextMessage(String text) {
        if (!isConnected || connectedThread == null || text == null || text.trim().isEmpty()) {
            return false;
        }
        try {
            String time = new SimpleDateFormat("HH:mm", Locale.getDefault()).format(new Date());
            long msgId = System.currentTimeMillis();

            JSONObject json = new JSONObject();
            json.put("type", "text");
            json.put("sender", localDisplayName);
            json.put("text", text.trim());
            json.put("time", time);
            json.put("id", msgId);

            connectedThread.write(json.toString());
            return true;
        } catch (Exception e) {
            return false;
        }
    }

    public synchronized void sendTyping() {
        if (!isConnected || connectedThread == null) return;
        try {
            JSONObject json = new JSONObject();
            json.put("type", "typing");
            json.put("sender", localDisplayName);
            connectedThread.write(json.toString());
        } catch (Exception ignored) {}
    }

    public void cleanup() {
        disableZeroFyleVisibility();
        stopDiscovery();
        unregisterDiscoveryReceiver();
        stopServerListener();
        if (connectedDevice != null) {
            unpairDevice(connectedDevice);
            connectedDevice = null;
        }
        unpairAllZeroFyleDevices();
        if (connectThread != null) {
            connectThread.cancel();
            connectThread = null;
        }
        if (connectedThread != null) {
            connectedThread.cancel();
            connectedThread = null;
        }
        isConnected = false;
    }

    // ------------------------------------------------------------------------
    // Thread: Server Socket (wartet auf Anfragen anderer ZeroFyle-Geräte)
    // ------------------------------------------------------------------------
    private class AcceptThread extends Thread {
        private final BluetoothServerSocket serverSocket;

        public AcceptThread() {
            BluetoothServerSocket tmp = null;
            if (hasConnectPermission()) {
                try {
                    tmp = bluetoothAdapter.listenUsingRfcommWithServiceRecord(SERVICE_NAME, ZERO_FYLE_UUID);
                } catch (Exception ignored) {}
            }
            serverSocket = tmp;
        }

        @Override
        public void run() {
            if (serverSocket == null) return;
            BluetoothSocket socket = null;
            while (!isConnected && !Thread.currentThread().isInterrupted()) {
                try {
                    socket = serverSocket.accept();
                } catch (Exception e) {
                    break;
                }
                if (socket != null) {
                    final BluetoothSocket pendingSocket = socket;
                    final BluetoothDevice remoteDevice = pendingSocket.getRemoteDevice();
                    String rawPeer = "ZeroFyle Nutzer";
                    try {
                        if (hasConnectPermission() && remoteDevice != null) {
                            rawPeer = remoteDevice.getName();
                        }
                    } catch (Exception ignored) {}
                    final String peerName = extractZeroFyleDisplayName(rawPeer);

                    mainHandler.post(() -> {
                        if (listener != null) {
                            listener.onIncomingConnectionRequest(remoteDevice, peerName, new ConnectionCallback() {
                                @Override
                                public void accept() {
                                    new Thread(() -> {
                                        synchronized (BluetoothOfflineManager.this) {
                                            try {
                                                if (serverSocket != null) serverSocket.close();
                                            } catch (Exception ignored) {}
                                            manageConnectedSocket(pendingSocket, remoteDevice);
                                        }
                                    }).start();
                                }

                                @Override
                                public void reject() {
                                    try {
                                        pendingSocket.close();
                                    } catch (Exception ignored) {}
                                    startServerListener();
                                }
                            });
                        } else {
                            try {
                                pendingSocket.close();
                            } catch (Exception ignored) {}
                            startServerListener();
                        }
                    });
                    break;
                }
            }
        }

        public void cancel() {
            try {
                if (serverSocket != null) serverSocket.close();
            } catch (Exception ignored) {}
            interrupt();
        }
    }

    // ------------------------------------------------------------------------
    // Thread: Client Verbindung aufbauen
    // ------------------------------------------------------------------------
    private class ConnectThread extends Thread {
        private final BluetoothDevice device;
        private BluetoothSocket socket;

        public ConnectThread(BluetoothDevice device) {
            this.device = device;
            BluetoothSocket tmp = null;
            if (hasConnectPermission()) {
                try {
                    tmp = device.createRfcommSocketToServiceRecord(ZERO_FYLE_UUID);
                } catch (Exception ignored) {}
            }
            socket = tmp;
        }

        @Override
        public void run() {
            if (socket == null) {
                notifyConnectionFailed("Socket konnte nicht erstellt werden");
                return;
            }
            if (bluetoothAdapter != null && hasScanPermission()) {
                try {
                    bluetoothAdapter.cancelDiscovery();
                } catch (Exception ignored) {}
            }

            try {
                socket.connect();
            } catch (Exception connectEx) {
                // Fallback via Reflection für manche Android-Geräte
                try {
                    Method m = device.getClass().getMethod("createRfcommSocket", new Class[]{int.class});
                    socket = (BluetoothSocket) m.invoke(device, 1);
                    if (socket != null) {
                        socket.connect();
                    }
                } catch (Exception fallbackEx) {
                    try {
                        socket.close();
                    } catch (Exception ignored) {}
                    notifyConnectionFailed("Verbindung fehlgeschlagen (Reichweite prüfen oder koppeln)");
                    return;
                }
            }

            synchronized (BluetoothOfflineManager.this) {
                connectThread = null;
                manageConnectedSocket(socket, device);
            }
        }

        public void cancel() {
            try {
                if (socket != null) socket.close();
            } catch (Exception ignored) {}
            interrupt();
        }
    }

    // ------------------------------------------------------------------------
    // Thread: Bidirektionale Datenübertragung
    // ------------------------------------------------------------------------
    private class ConnectedThread extends Thread {
        private final BluetoothSocket socket;
        private BufferedReader reader;
        private BufferedWriter writer;

        public ConnectedThread(BluetoothSocket socket) {
            this.socket = socket;
            try {
                reader = new BufferedReader(new InputStreamReader(socket.getInputStream(), StandardCharsets.UTF_8));
                writer = new BufferedWriter(new OutputStreamWriter(socket.getOutputStream(), StandardCharsets.UTF_8));
            } catch (Exception ignored) {}
        }

        @Override
        public void run() {
            if (reader == null || writer == null) {
                notifyConnectionFailed("Streams konnten nicht initialisiert werden");
                return;
            }

            // Sende sofort Handshake mit eigenem Nutzernamen
            try {
                JSONObject hs = new JSONObject();
                hs.put("type", "handshake");
                hs.put("sender", localDisplayName);
                write(hs.toString());
            } catch (Exception ignored) {}

            String line;
            while (!Thread.currentThread().isInterrupted()) {
                try {
                    line = reader.readLine();
                    if (line == null) {
                        break; // Verbindung getrennt
                    }
                    final String rawJson = line.trim();
                    if (rawJson.isEmpty()) continue;

                    mainHandler.post(() -> handleIncomingRaw(rawJson));
                } catch (Exception e) {
                    break;
                }
            }

            // Disconnected
            synchronized (BluetoothOfflineManager.this) {
                isConnected = false;
                if (connectedDevice != null) {
                    unpairDevice(connectedDevice);
                    connectedDevice = null;
                }
                unpairAllZeroFyleDevices();
                connectedThread = null;
            }
            mainHandler.post(() -> {
                if (listener != null) {
                    listener.onConnectionStateChanged(false, null, "Verbindung beendet");
                }
            });
            startServerListener();
        }

        public synchronized void write(String data) {
            if (writer == null) return;
            new Thread(() -> {
                try {
                    writer.write(data);
                    writer.newLine();
                    writer.flush();
                } catch (Exception ignored) {}
            }).start();
        }

        public void cancel() {
            try {
                socket.close();
            } catch (Exception ignored) {}
            interrupt();
        }
    }

    private synchronized void manageConnectedSocket(BluetoothSocket socket, BluetoothDevice device) {
        if (connectedThread != null) {
            connectedThread.cancel();
            connectedThread = null;
        }

        this.connectedDevice = device;

        String peerName = "Gegenüber";
        try {
            if (hasConnectPermission() && device != null) {
                peerName = device.getName();
            }
        } catch (Exception ignored) {}
        if (peerName == null || peerName.isEmpty()) peerName = "Gegenüber";
        this.connectedPeerName = peerName;
        this.isConnected = true;

        connectedThread = new ConnectedThread(socket);
        connectedThread.start();

        final String finalPeer = peerName;
        mainHandler.post(() -> {
            if (listener != null) {
                listener.onConnectionStateChanged(true, finalPeer, null);
            }
        });
    }

    private void handleIncomingRaw(String rawJson) {
        try {
            JSONObject obj = new JSONObject(rawJson);
            String type = obj.optString("type", "");

            if ("handshake".equals(type)) {
                String sender = obj.optString("sender", "");
                if (!sender.isEmpty()) {
                    this.connectedPeerName = sender;
                    if (listener != null) {
                        listener.onConnectionStateChanged(true, sender, null);
                    }
                }
                // Antworte mit Handshake-Ack
                try {
                    JSONObject ack = new JSONObject();
                    ack.put("type", "handshake_ack");
                    ack.put("sender", localDisplayName);
                    if (connectedThread != null) {
                        connectedThread.write(ack.toString());
                    }
                } catch (Exception ignored) {}
            } else if ("handshake_ack".equals(type)) {
                String sender = obj.optString("sender", "");
                if (!sender.isEmpty()) {
                    this.connectedPeerName = sender;
                    if (listener != null) {
                        listener.onConnectionStateChanged(true, sender, null);
                    }
                }
            } else if ("text".equals(type)) {
                String sender = obj.optString("sender", connectedPeerName);
                String text = obj.optString("text", "");
                String time = obj.optString("time", "");
                long id = obj.optLong("id", System.currentTimeMillis());
                if (!text.isEmpty() && listener != null) {
                    listener.onMessageReceived(sender, text, time, id);
                }
            } else if ("typing".equals(type)) {
                String sender = obj.optString("sender", connectedPeerName);
                if (listener != null) {
                    listener.onPeerTyping(sender);
                }
            }
        } catch (Exception ignored) {}
    }

    private void notifyConnectionFailed(String errorMsg) {
        isConnected = false;
        mainHandler.post(() -> {
            if (listener != null) {
                listener.onConnectionStateChanged(false, null, errorMsg);
            }
        });
        startServerListener();
    }
}
