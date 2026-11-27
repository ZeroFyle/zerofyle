# 🛡️ ZeroFyle

<p align="center">
  <img src="Android/res/drawable/ic_launcher_round.png" width="96" height="96" alt="ZeroFyle Logo" />
</p>

<p align="center">
  <b>The Sub-1MB, Zero-Knowledge & Off-Grid Mesh Messenger for Android</b><br>
  <i>True privacy, mathematical client-side cryptography, and decentralized survival communication.</i>
</p>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-GPLv3-blue.svg" alt="License: GPLv3"></a>
  <img src="https://img.shields.io/badge/Platform-Android%207.0%2B-green.svg" alt="Platform: Android">
  <img src="https://img.shields.io/badge/Size-%3C%20400%20KB-brightgreen.svg" alt="Size: Sub-1MB">
  <img src="https://img.shields.io/badge/Trackers-0%25-success.svg" alt="Trackers: 0%">
  <img src="https://img.shields.io/badge/Encryption-AES--256--GCM%20%7C%20RSA-red.svg" alt="Encryption: AES-256-GCM">
  <img src="https://img.shields.io/badge/Offline-Bluetooth%20Mesh-orange.svg" alt="Offline: Bluetooth Mesh">
</p>

---

## 🌟 Why ZeroFyle?

Mainstream messengers (WhatsApp, Telegram, Signal) require phone numbers, run on massive cloud infrastructures, and become completely useless when power, internet, or cellular towers go down. Moreover, typical modern apps weigh between 80 MB and 200 MB and consume huge battery and RAM resources.

**ZeroFyle** was built from the ground up with a radical cypherpunk philosophy:
1. **Ultra-Lightweight:** Less than **400 KB** total APK size. Instant launch, minimal memory footprint, zero bloat.
2. **Zero-Knowledge by Design:** All cryptographic keys and plaintext operations exist strictly on your device. The server only sees and stores encrypted ciphertext.
3. **Off-Grid Resilient:** Built-in **Bluetooth Mesh** network enables text and file sharing directly device-to-device when internet connectivity is severed.
4. **Swiss-Army Privacy Vault:** Includes hidden **Ghost Chats** (decoy PIN mode), **Anti-Intruder Photo Alarms**, **Encrypted P2P Voice Calls**, **Webradio**, **WeatherGPS**, and an **Encrypted Calendar**.

---

## 🚀 Key Features

### 🔐 1. Mathematical Zero-Knowledge Cryptography
* **Client-Side E2EE:** Messages, audio recordings, avatars, and file attachments are encrypted with **AES-256-GCM** using client-generated keys.
* **Public Key Infrastructure:** Asymmetric key exchange via **RSA-4096 / ECC** public/private key pairs.
* **No Phone Numbers:** No SIM cards, phone numbers, or Google accounts required to register or communicate.

### 📡 2. Off-Grid Bluetooth Mesh (No Internet Needed)
* **Local Crisis & Emergency Mode:** Communicate in subways, basements, remote outdoor areas, or during severe blackout emergencies.
* **Automatic Peer Discovery:** Scans and connects via Bluetooth Low Energy (BLE) and RFCOMM without requiring Wi-Fi or cellular data.

### 👻 3. Steganographic Ghost Chat & Intruder Alert
* **Decoy Mode / Dual Identity:** If forced to unlock your phone, enter your standard decoy PIN to show a safe, harmless chat list. Your private sensitive chats remain mathematically invisible until your secret Ghost Passcode is supplied.
* **Intruder Photo Capture:** The front camera silently snaps a photo whenever an incorrect PIN or pattern is attempted, storing an immutable tamper-evident security audit log.

### 📞 4. Encrypted P2P Voice Telephony
* Full-duplex live audio calls directly between peers with real-time PCM audio streaming.
* Background call alerts with synchronized audio management and zero ongoing ringtone loops.

### 🧰 5. Daily Utilities Built-In
* **Live Webradio:** Built-in streaming audio player with Eco, Standard, and HD bitrates.
* **WeatherGPS:** Satellite and radar weather forecasts powered by Open-Meteo.
* **Encrypted Calendar:** Private appointment tracker with native Android local alarm notifications.

---

## 📁 Repository Structure

```
zerofyle/
├── Android/                    # Complete Android Client
│   ├── src/                    # Handcrafted native Java sources
│   │   └── com/sheychatv2/app/
│   │       ├── MainActivity.java
│   │       ├── BluetoothOfflineManager.java
│   │       ├── SheyChatWatcherService.java
│   │       └── ...
│   ├── res/                    # Drawables, layouts, and system icons
│   ├── AndroidManifest.xml     # Permissions and activity declarations
│   └── build_apk.ps1           # Standalone high-speed build script
├── Server/                     # ZeroFyle Backend (PHP & MySQL)
│   ├── config.sample.php       # Server configuration template
│   ├── login.php               # Authentication & DB health monitor
│   ├── messages.php            # E2EE message dispatcher
│   ├── calls.php               # P2P voice signaling
│   ├── groups.php              # E2EE group chat management
│   ├── watcher.php             # Background push/watcher handler
│   └── setup_database.sql      # Database schema
├── LICENSE                     # GNU General Public License v3 (GPLv3)
└── README.md                   # Project documentation
```

---

## 🛠️ Building the Android APK

ZeroFyle doesn't use heavy, slow Gradle daemons. It compiles natively in under **3 seconds** using standard Android developer tools.

### Prerequisites:
* **JDK 17** (or newer)
* **Android SDK Build-Tools** (`aapt2`, `d8`, `android.jar`)
* **uber-apk-signer** (or standard `apksigner`)

### Build Steps:
1. Open PowerShell and navigate to `Android/`:
   ```powershell
   cd Android
   ```
2. Verify paths in `build_apk.ps1` or set your environment variables:
   ```powershell
   $env:JAVA_HOME = "C:\Path\To\Your\JDK"
   $env:ANDROID_TOOLS = "C:\Path\To\Your\Android\Tools"
   ```
3. Run the build script:
   ```powershell
   .\build_apk.ps1
   ```
4. Your clean, signed **`zerofyle.apk`** will be generated in seconds!

---

## 🌐 Self-Hosting the Server

You can easily host your own ZeroFyle communication node on any VPS, dedicated server, or Raspberry Pi.

### Requirements:
* Linux server with **Apache** or **Nginx**
* **PHP 7.4+** or **PHP 8.x** with `mysqli` extension enabled
* **MySQL 5.7+** or **MariaDB 10.3+**
* SSL/TLS certificate (e.g. Let's Encrypt)

### Setup:
1. Copy the contents of `Server/` to your web server document root (e.g. `/var/www/html/`).
2. Import `setup_database.sql` into your MySQL database:
   ```bash
   mysql -u your_user -p your_database < setup_database.sql
   ```
3. Copy `config.sample.php` to `config.php`:
   ```bash
   cp config.sample.php config.php
   ```
4. Edit `config.php` with your database credentials:
   ```php
   define('DB_HOST', 'localhost');
   define('DB_NAME', 'your_database_name');
   define('DB_USER', 'your_database_user');
   define('DB_PASS', 'your_super_secret_password');
   ```
5. Point your Android client's `DEFAULT_SERVER_URL` in `MainActivity.java` to your domain (`https://yourdomain.com/login.php`).

---

## 🔒 Security & Kerckhoffs's Principle

ZeroFyle strictly adheres to **Kerckhoffs's Principle**: *A cryptosystem should be secure even if everything about the system, except the key, is public knowledge.*

* **No Backdoors:** All client code is open source and verifiable.
* **Ephemeral Memory:** Sensitive keys are wiped from memory as soon as cryptographic operations complete.
* **Encrypted Storage:** Offline caches and local preferences are encrypted at rest.

---

## 📜 License

This project is licensed under the **GNU General Public License v3.0 (GPLv3)**.  
See the [LICENSE](LICENSE) file for details.

---

<p align="center">
  <b>ZeroFyle Project</b> • Built for freedom, privacy, and true resilience.
</p>
