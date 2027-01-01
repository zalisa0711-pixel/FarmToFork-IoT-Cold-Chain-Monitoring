# FarmToFork AI – IoT Cold-Chain Monitoring System

## Project Overview

FarmToFork AI is an IoT-based cold-chain monitoring system developed to monitor temperature and relative humidity during the handling and distribution of perishable produce. The project uses an M5StickS3 microcontroller with a DHT22 sensor to collect environmental readings and transmit monitoring data for storage, analysis and reporting.

The system combines sensor monitoring, data validation, anomaly detection, shelf-life estimation and tamper-evident record linking.

## Project Objectives

- Monitor temperature and relative humidity.
- Record monitoring information across defined supply-chain stages.
- Distinguish live sensor readings from demonstration and simulator records.
- Validate incoming data before it is accepted into the monitoring log.
- Identify unusual temperature behaviour and possible door-related anomalies.
- Estimate remaining product life using a Q10-based calculation.
- Maintain a SHA-256 hash-linked record history to help detect changes to logged records.
- Provide structured data for dashboard reporting.

## System Architecture

The project combines these components:

1. **Sensor and device layer** – M5StickS3 (ESP32-S3) with a DHT22 temperature and humidity sensor.
2. **Firmware layer** – Arduino-based firmware developed using PlatformIO.
3. **Backend layer** – PHP scripts hosted on AwardSpace for data ingestion and supporting backend functions.
4. **Database layer** – MySQL database managed through phpMyAdmin.
5. **Spreadsheet integration** – Google Apps Script receives JSON POST requests and records monitoring data in Google Sheets.
6. **Analytics and reporting layer** – monitoring records and calculated indicators support review and dashboard reporting.

### High-level data flow

```text
DHT22 Sensor
     |
     v
M5StickS3 (ESP32-S3)
     |
     v
Device Firmware
     |
     v
PHP Backend / Data Ingestion
     |
     +------> MySQL Database
     |
     +------> Google Apps Script Web App
                    |
                    v
               Google Sheets
                    |
                    v
              Dashboard / Reports
```

*Note: This is a high-level representation of the project's integration. The exact active route and synchronisation behaviour depend on the deployed firmware and backend configuration.*

## Hardware Components

| Component | Role |
|---|---|
| M5StickS3 (ESP32-S3) | Microcontroller used to collect and transmit monitoring data |
| DHT22 sensor | Measures temperature and relative humidity |
| Connecting wires | Connect the sensor to the microcontroller |

## Software and Technologies

| Technology | Purpose |
|---|---|
| Arduino framework / PlatformIO | Firmware development and device configuration |
| C++ | ESP32 firmware implementation |
| Google Apps Script | JSON endpoint, validation, analytics and Google Sheets integration |
| PHP | Server-side ingestion and backend functions |
| MySQL | Relational data storage |
| phpMyAdmin | Database administration and SQL export |
| Google Sheets | Monitoring log and spreadsheet-based data access |
| GitHub | Source-code version control and project documentation |

## Supply-Chain Monitoring Stages

The Google Apps Script validates the incoming `Stage` field against these values:

1. `Farm Packhouse`
2. `Reefer Transit`
3. `Cold Hub Arrival`
4. `Retail Display`

## Monitoring and Analytics Functions

The Google Apps Script (Live Analytics Version 4.0) includes the following functions.

### 1. Input and sensor validation

The `doPost(e)` endpoint parses incoming JSON and validates required fields, supply-chain stage, door status, reading mode, demonstration mode, sensor status, upload trigger, temperature and humidity ranges.

For live records, the script checks that valid raw DHT22 readings are supplied and that evaluated temperature and humidity correspond to the raw sensor values within configured tolerances.

### 2. Rolling Z-Score anomaly detection

The analytics engine calculates a temperature Z-Score using a stage-specific seed baseline or recent qualifying cold-chain readings. The configured anomaly threshold is `2.50`.

### 3. Thermal velocity

Thermal velocity estimates the rate of temperature change over time, expressed in degrees Celsius per minute, using the current and previous available readings.

### 4. Door Physics check

The door-physics check evaluates temperature increase and relative-humidity decrease patterns. It can flag a possible physics-based tamper condition when the observed pattern occurs while the recorded door status is closed.

### 5. Arrhenius Q10 remaining-life estimate

The Q10 calculation estimates remaining life in hours based on temperature. The current script uses a Q10 factor of `4.0`, a reference temperature of `2°C` and a baseline of `168 hours at 2°C`.

### 6. SHA-256 hash-linked records

Each accepted record is included in a SHA-256 hash calculation together with the previous record's hash. This creates a linked record sequence intended to make unauthorised changes to the recorded history detectable. The implementation identifies the chain as version `V3`.

## Repository Structure

```text
FarmToFork-IoT-Cold-Chain-Monitoring/
└── Farm-to-Fork/
    ├── Database/
    │   └── [database structure export].sql
    ├── ESP32_Firmware/
    │   ├── platformio.ini
    │   └── src/
    │       └── main.cpp
    ├── Google_Apps_Script/
    │   └── Code.gs
    ├── PHP_Backend/
    │   ├── audit.php
    │   ├── db.php
    │   ├── export_csv.php
    │   ├── ingest.php
    │   └── passport.php
    └── README.md
```

The database SQL file is an exported database structure. Do not commit live database records, passwords or production credentials.

## Configuration and Deployment Notes

- Configure the device's Wi-Fi settings locally in the firmware. Do not publish Wi-Fi credentials.
- Configure database connection details on the hosting environment. Do not publish database usernames or passwords.
- Deploy the Google Apps Script as a web app and configure the correct endpoint in the relevant backend/device settings.
- Confirm that the database schema and PHP backend configuration match the deployed application.
- Test the system with non-production data before using it for operational monitoring.

Deployment values, URLs and credentials are intentionally excluded from this repository.

## Data and Security Considerations

- Do not commit passwords, API keys, access tokens, private URLs or other secrets.
- Keep production credentials in the hosting environment or local configuration files excluded from version control.
- The SHA-256 hash chain provides tamper-evidence for linked records; it should not be described as a decentralised blockchain.
- A database structure export should not contain actual user, shipment or sensor records unless those records have been deliberately anonymised and approved for publication.

## Project Status

This repository contains the source-code components and database structure associated with the FarmToFork AI cold-chain monitoring project. Refer to the source files for implementation details. Deployment settings and service credentials are maintained separately from the public source repository.

## Author

Developed as an academic IoT project.
