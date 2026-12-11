# Smart Waste Management System (SWMS)

Arduino/ESP32-based Smart Waste Management System with a real-time **PHP + MySQL Web Content Management System (CMS)**. Monitors bin fill level, waste weight, and deposit events via ESP32 Wi-Fi HTTP telemetry (`readings.php`) and manages bins, schedules, alerts, devices, and reports in a web dashboard.

---

## Requirements

- **Web Server & Database:** [XAMPP](https://www.apachefriends.org/) (`Apache` + `MariaDB/MySQL` + `PHP 8.0+`)
- **Microcontroller IDE:** [Arduino IDE 2.3.x](https://www.arduino.cc/en/software)
- **ESP32 Board Core:** `esp32` by Espressif Systems (`v3.3.x`)
- **Arduino Library:** `LiquidCrystal_I2C` (`v2.0.0`)
- **USB Driver (Windows):** Silicon Labs `CP210x` USB-to-UART Bridge driver *(or WCH `CH340/CH341` depending on your ESP32 board)*

---

## 1. Web CMS Setup (XAMPP + MySQL)

1. **Copy the project into XAMPP `htdocs`:**
   - Place this repository folder inside your XAMPP `htdocs` directory named **`smart_waste`**:
     - Standard XAMPP: `C:\xampp\htdocs\smart_waste`
     - Custom Documents XAMPP: `C:\Users\<YourUser>\Documents\xampp\htdocs\smart_waste`
   - *(Keeping the folder name `smart_waste` matches the default `READINGS_URL` in `swms.cpp`.)*

2. **Start Apache & MySQL:**
   - Open **XAMPP Control Panel** and click **Start** on both **Apache** and **MySQL**.

3. **Import the Database (`smart_waste.sql`):**
   - **Option A (phpMyAdmin):**
     1. Open `http://localhost/phpmyadmin`.
     2. Click the **Import** tab at the top.
     3. Choose **`smart_waste.sql`** from this folder and click **Import / Go**.
   - **Option B (MySQL CLI):**
     ```bat
     mysql -u root < smart_waste.sql
     ```
   - This automatically creates the `smart_waste` database with all **8 required tables** (`users`, `waste_bins`, `devices`, `sensor_readings`, `waste_records`, `collection_schedules`, `collection_logs`, `notifications`), plus default bins (`BIN_01`, `BIN_02`) and default accounts.

4. **Database & API Configuration (`config.php`):**
   - Defaults work out of the box on XAMPP (`host = 127.0.0.1`, `db = smart_waste`, `user = root`, empty password `''`).
   - If your MySQL uses a password or non-default host, edit `config.php` or set environment variables `SWMS_DB_HOST`, `SWMS_DB_NAME`, `SWMS_DB_USER`, `SWMS_DB_PASS`, and `SMART_WASTE_API_TOKEN` (defaults to `LOCAL_SMART_WASTE_DEV_TOKEN`).

---

## 2. Opening the CMS & Default Logins

Open your browser to **`http://localhost/smart_waste/`** and sign in with any of the seeded accounts:

| Role | Email | Password |
| --- | --- | --- |
| **Admin** | `BSIT3D@gmail.com` | `BSIT3D` |
| **Admin** | `admin@swms.local` | `admin1234` |
| **Collector** | `collector@swms.local` | `collector123` |

*(You can create, deactivate, or reset accounts anytime under **User Management** when logged in as an Admin.)*

### Included CMS Modules (`9/9`)
1. **Login & User Management** (`index.php`, `user.php`, `logout.php`, `users.php`)
2. **Dashboard & Analytics** (`landing.php`) — 5s live KPI cards, bin progress cards, Chart.js live fill & 7-day trends, toast alerts
3. **Sensor & Device Health** (`devices.php`) — 5s live online/offline heartbeat (`<= 30s`), IP, RSSI, component diagnostics
4. **Notifications & Alerts** (`notifications.php`) — 5s live alert feed + global unread count badges
5. **Bin Management** (`bins.php`) — Register/edit `BIN_01`, `BIN_02`, locations, max weight limits, active toggles
6. **Waste Level Monitoring** (`monitoring.php`) — 5s live sensor cards + auto-refreshing raw packet log
7. **Waste Collection Records** (`records.php`) — Completed pickup logs + automated/manual waste deposit events
8. **Collection Schedules** (`schedules.php`) — Schedule pickups, mark completed into logs, or cancel
9. **Daily / Weekly / Monthly Reports** (`reports.php`) — Summary totals, Chart.js comparison, CSV export, print view

---

## 3. ESP32 Firmware Setup (`swms.cpp`)

1. **Install USB Driver & Arduino Packages:**
   - Install the **Silicon Labs CP210x** (or **CH340**) driver so your ESP32 appears as a `COM` port in Device Manager.
   - In **Arduino IDE 2.3.x**:
     - Open **Boards Manager** (`Ctrl+Shift+B`), search **`esp32`**, and install **`esp32` by Espressif Systems** (`3.3.x`).
     - Open **Library Manager** (`Ctrl+Shift+I`), search **`LiquidCrystal_I2C`**, and install **`LiquidCrystal_I2C` (`2.0.0`)**.

2. **Create the Arduino Sketch:**
   - Copy `swms.cpp` into an Arduino sketch folder named `swms\swms.ino` (Arduino IDE requires the `.ino` filename to match its parent folder).

3. **Configure Wi-Fi & Server URL at the Top of the Sketch:**
   - Find your PC's local IPv4 address by running `ipconfig` in Command Prompt (look for `IPv4 Address`, e.g. `192.168.1.50` or `192.168.254.101`).
   - Edit these lines in `swms.ino`:
     ```cpp
     #define ENABLE_TOUCHLESS_LID false  // false = Manual Lid | true = 2x HC-SR04 + Dual Servos

     const char* WIFI_SSID     = "YOUR_WIFI_SSID";
     const char* WIFI_PASSWORD = "YOUR_WIFI_PASSWORD";
     const char* READINGS_URL  = "http://YOUR_PC_IPV4/smart_waste/readings.php";
     const char* API_TOKEN     = "LOCAL_SMART_WASTE_DEV_TOKEN";
     const char* BIN_CODE      = "BIN_01"; // Use "BIN_02" on second bin
     ```
   - Set `SWMS_LCD_MODE` to `2004` (`20×4`), `1604` (`16×4`), or `1602` (`16×2`).
   - Ensure your PC and ESP32 are on the **same Wi-Fi/LAN network** and allow Apache (`httpd.exe`) through Windows Defender Firewall for Private Networks if the ESP32 gets connection timeouts.

4. **Arduino IDE Upload Settings (`Tools` menu):**
   - **Board:** `ESP32 Dev Module`
   - **Port:** `COMx` (your `Silicon Labs CP210x` port)
   - **Flash Mode:** **`DIO`** *(prevents `invalid header` boot loops on clone flash chips)*
   - **Flash Frequency:** **`40MHz`**
   - **Upload Speed:** `921600` *(drop to `115200` if upload disconnects; hold **`BOOT`** during `Connecting...` if `0x13` appears)*
   - **Serial Monitor:** **`115200` baud** (commands: `z` tare scale, `c<g>` calibrate weight, `e` set empty dist, `f` set full dist, `w<g>` max bin weight, `m` mute buzzer, `p` force HTTP POST)

---

## 4. ESP32 Pinout Summary

| Component | ESP32 GPIO | Notes |
| --- | --- | --- |
| **I2C LCD (`SDA` / `SCL`)** | `GPIO21` / `GPIO22` | Powered at `5V`; auto-scans `0x27` / `0x3F` |
| **HC-SR04 #1 Fill (`TRIG` / `ECHO`)** | `GPIO18` / `GPIO19` | `5V` sensor; `ECHO` stepped down via `1 kΩ + 2 kΩ` divider (`3.33V`) |
| **HX711 Load Cell (`DT` / `SCK`)** | `GPIO33` / `GPIO25` | Powered at **`3.3V`** (`Red→E+`, `Blk→E-`, `Wht→A-`, `Grn→A+`) |
| **FC-51 IR Sensor (`OUT`)** | `GPIO34` | Input-only, powered at **`3.3V`** (Active-LOW) |
| **KY-016 RGB (`R` / `G` / `B`)** | `GPIO4` / `GPIO16` / `GPIO17` | Common-Cathode (`-` to `GND`) |
| **Piezo Buzzer** | `GPIO23` | Active-HIGH digital / `2 kHz` tone |
| **Onboard Blue LED** | `GPIO2` | `1 Hz` live heartbeat |
| **HC-SR04 #2 Presence** *(Touchless)* | `GPIO32` / `GPIO35` | `5V` sensor; `ECHO` via `1 kΩ + 2 kΩ` divider (`ENABLE_TOUCHLESS_LID true`) |
| **Dual Servos (`L` / `R`)** *(Touchless)* | `GPIO26` / `GPIO27` | `50 Hz` LEDC mirrored; use a `5V / 2A` supply for dual servos |

> **Clone Board Safety Warning:** Never connect wires to `GPIO6–11` (`CLK / SD0 / SD1 / D2 / D3 / CMD`) or pull `GPIO12` HIGH at boot. Some 38-pin ESP32 clones misprint `GND` on the `CMD` pin next to `5V` — leave that pin empty and use the dedicated `GND` pins instead.

---

## 5. Quick API Test (Without Hardware Connected)

Once Apache + MySQL are running, you can test `readings.php` and watch `BIN_01` flip `ONLINE` on the dashboard by running this in **PowerShell**:

```powershell
Invoke-RestMethod -Method Post -Uri "http://localhost/smart_waste/readings.php" `
  -Headers @{ "X-API-Key" = "LOCAL_SMART_WASTE_DEV_TOKEN" } `
  -ContentType "application/json" `
  -Body '{"bin_code":"BIN_01","distance_cm":7.5,"fill_percent":77,"weight_kg":3.45,"ir_detected":true,"ir_deposit_event":true,"bin_status":"near_full","led_on":true,"buzzer_on":false,"lcd_message":"BIN_01 | 77% | 3.45kg | NEARLY FULL"}'
```
