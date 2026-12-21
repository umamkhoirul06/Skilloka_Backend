<div align="center">

# 🎓 Skilloka — Backend API

**Kompetensi Tanpa Batas**

Platform pencarian & pemesanan Lembaga Pelatihan Kerja (LPK) — REST API berbasis Laravel yang melayani aplikasi mobile Flutter dan dashboard web Admin/Super Admin.

[![Laravel](https://img.shields.io/badge/Laravel-FF2D20?style=flat&logo=laravel&logoColor=white)](https://laravel.com)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-4169E1?style=flat&logo=postgresql&logoColor=white)](https://www.postgresql.org)
[![Docker](https://img.shields.io/badge/Docker-2496ED?style=flat&logo=docker&logoColor=white)](https://www.docker.com)
[![Redis](https://img.shields.io/badge/Redis-DC382D?style=flat&logo=redis&logoColor=white)](https://redis.io)

</div>

---

## 📖 Tentang Proyek

**Skilloka** lahir dari masalah nyata: informasi soal Lembaga Pelatihan Kerja (LPK) di Indonesia masih tersebar dan sulit diakses, sehingga calon peserta pelatihan kesulitan menemukan lembaga yang terpercaya, mengetahui jenis kursus yang tersedia, dan melakukan pendaftaran.

Repo ini adalah **otak dari sistem** — API server dan backend management yang menangani:

- 🔐 Autentikasi berbasis OTP (nomor telepon)
- 🏫 Manajemen data LPK, kursus, kategori, dan jadwal
- 📅 Alur booking kursus end-to-end dengan pengecekan kuota real-time
- 💳 Integrasi payment gateway untuk booking & langganan
- 💬 Chatbot pintar yang terhubung ke layanan AI pihak ketiga
- 📋 Rekap absensi peserta per sesi kursus
- 🏅 Penerbitan sertifikat pelatihan
- ✅ Alur verifikasi LPK oleh Super Admin

Dikembangkan sebagai proyek Proyek 3 Program Studi D4 Rekayasa Perangkat Lunak, Politeknik Negeri Indramayu, dengan metode **DevOps** — dari perencanaan hingga deployment dan monitoring berkelanjutan.

### Mengapa dibangun seperti ini?

| Peran | Yang bisa dilakukan |
|---|---|
| 👤 **User** | Cari LPK & kursus, filter lokasi, booking, bayar, berlangganan, chatbot, kelola profil & avatar, lihat sertifikat |
| 🏫 **Admin LPK** | Kelola kursus, jadwal, booking, siswa, absensi, pembayaran, sertifikat, dan konten |
| 👑 **Super Admin** | Kelola user, kelola LPK, kelola kategori, verifikasi LPK |

---

## 🏗️ Arsitektur

```
┌─────────────────┐       HTTPS/REST        ┌──────────────────────┐
│  Flutter Mobile  │ ◄─────────────────────► │   Laravel API Server │
│   (User App)     │                         │   (repo ini)         │
└─────────────────┘                         └──────────┬───────────┘
                                                         │
┌─────────────────┐       Browser/Web                   │
│  Admin LPK &     │ ◄───────────────────────────────────┤
│  Super Admin     │                                     │
└─────────────────┘                                      │
                                              ┌───────────┴───────────┐
                                              │                       │
                                       ┌──────▼─────┐         ┌───────▼──────┐
                                       │ PostgreSQL │         │ Redis Cache  │
                                       └────────────┘         └──────────────┘
                                              │
                                    ┌─────────┴─────────┐
                                    │                    │
                             ┌──────▼─────┐      ┌───────▼───────┐
                             │ Meilisearch│      │ Payment GW /  │
                             │  (search)  │      │ AI Chatbot API│
                             └────────────┘      └───────────────┘
```

**Stack inti:**
- **Framework:** Laravel (PHP)
- **Database:** PostgreSQL
- **Cache & Queue:** Redis
- **Search engine:** Meilisearch (pencarian LPK/kursus yang cepat)
- **Reverse proxy:** Nginx Proxy Manager + TLS/HTTPS
- **Containerisasi:** Docker & Docker Compose
- **CI/CD:** GitHub Actions → deploy otomatis ke VPS

---

## ✨ Fitur Utama API

- `POST /api/login` & `POST /api/verify-otp` — autentikasi berbasis OTP
- `GET /api/lpk` & `GET /api/kursus/{id}` — direktori LPK dan detail kursus
- `POST /api/booking` — pemesanan kursus dengan validasi kuota
- `POST /api/subscribe` & `GET /api/subscription/status` — layanan berlangganan
- `POST /api/chatbot/message` — chatbot bantuan otomatis
- `PUT /api/profile/avatar` — personalisasi profil dengan avatar animasi
- `POST /api/absensi` & `GET /api/absensi/{kursus_id}` — kelola & rekap absensi

Keamanan: autentikasi token, Role-Based Access Control (User / Admin LPK / Super Admin), validasi input di sisi server, dan komunikasi penuh melalui HTTPS/TLS.

---

## 🚀 Instalasi & Setup

### Prasyarat

- PHP ≥ 8.1 & Composer
- PostgreSQL
- Redis
- Docker & Docker Compose *(disarankan untuk kemudahan setup)*
- Node.js & npm *(jika ada asset front-end admin)*

### Opsi A — Menjalankan dengan Docker (disarankan)

```bash
# 1. Clone repo
git clone https://github.com/<username>/skilloka_backend.git
cd skilloka_backend

# 2. Salin file environment
cp .env.example .env

# 3. Build & jalankan container
docker compose up -d --build

# 4. Masuk ke container app, install dependency & generate key
docker compose exec app composer install
docker compose exec app php artisan key:generate

# 5. Jalankan migrasi & seeder
docker compose exec app php artisan migrate --seed
```

Aplikasi akan berjalan sesuai port yang dikonfigurasi di `docker-compose.yml` (mis. `http://localhost:8080`).

### Opsi B — Setup manual (tanpa Docker)

```bash
# 1. Clone repo
git clone https://github.com/<username>/skilloka_backend.git
cd skilloka_backend

# 2. Install dependency PHP
composer install

# 3. Salin & konfigurasi environment
cp .env.example .env
php artisan key:generate
```

Atur koneksi database di `.env`:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=skilloka
DB_USERNAME=postgres
DB_PASSWORD=secret

REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

```bash
# 4. Migrasi database
php artisan migrate --seed

# 5. Jalankan server lokal
php artisan serve
```

Server akan aktif di `http://127.0.0.1:8000`.

### Menjalankan Test

```bash
php artisan test
```

---

## 📂 Struktur Direktori (ringkas)

```
skilloka_backend/
├── app/                # Models, Controllers, Services
├── database/
│   ├── migrations/     # Skema tabel (users, lpks, kursus, booking, dst.)
│   └── seeders/
├── routes/
│   └── api.php         # Definisi endpoint API
├── tests/               # Automated test
├── Dockerfile
├── docker-compose.yml
└── .env.example
```

---

## 🗄️ Model Data Utama

`users` · `lpks` · `kategori` · `kursus` · `jadwal` · `booking` · `pembayaran` · `langganan` · `absensi` · `sertifikat` · `content` · `chatbot_log` · `verifikasi_lpk` · `notifikasi` · `audit_logs` · `avatar`

Relasi lengkap tersedia pada ERD dan Class Diagram di dokumen proyek (SRS & Proposal).

---

## 👥 Tim Pengembang

Proyek ini dikembangkan oleh Kelompok 3, D4 Rekayasa Perangkat Lunak — Politeknik Negeri Indramayu:

| Nama | NIM |
|---|---|
| Khoirul Umam | 2405029 |
| Wulan Aulia | 2405067 |
| Nela Farokh Rahmayanti | 2405007 |
| Faris Fathurrahman | 2405069 |

---

## 📄 Lisensi

Proyek ini dikembangkan untuk keperluan akademik (Proyek 3, Jurusan Teknik Informatika, Politeknik Negeri Indramayu).

</div>
