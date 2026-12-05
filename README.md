# 📘 iSQL — Hệ Thống Luyện Tập & Thi Thực Hành SQL (UIT)

[![React](https://img.shields.io/badge/React-18.x-61DAFB?style=for-the-badge&logo=react&logoColor=black)](https://react.dev/)
[![TypeScript](https://img.shields.io/badge/TypeScript-5.x-3178C6?style=for-the-badge&logo=typescript&logoColor=white)](https://www.typescriptlang.org/)
[![Vite](https://img.shields.io/badge/Vite-6.x-646CFF?style=for-the-badge&logo=vite&logoColor=white)](https://vitejs.dev/)
[![Laravel](https://img.shields.io/badge/Laravel-11.x-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![PHP](https://img.shields.io/badge/PHP-8.3-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![MySQL](https://img.shields.io/badge/MySQL-8.0-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://www.mysql.com/)
[![SQL Server](https://img.shields.io/badge/SQL_Server-2022_Sandbox-CC292B?style=for-the-badge&logo=microsoftsqlserver&logoColor=white)](https://www.microsoft.com/sql-server)
[![Redis](https://img.shields.io/badge/Redis-Cache-DC382D?style=for-the-badge&logo=redis&logoColor=white)](https://redis.io)
[![Docker](https://img.shields.io/badge/Docker-Ready-2496ED?style=for-the-badge&logo=docker&logoColor=white)](https://www.docker.com/)

Hệ thống Fullstack (**React + TypeScript** Frontend & **Laravel 11** Backend API) phục vụ việc **Luyện tập, Làm bài tập, Thi thực hành, Chấm điểm & Phúc khảo Cơ sở dữ liệu SQL** dành cho sinh viên, giảng viên, giáo vụ khoa và quản trị viên trường **Đại học Công nghệ Thông tin — ĐHQG-HCM (UIT)**.

---

## 🏗️ Kiến Trúc Hệ Thống (Dual-Database Architecture)

Hệ thống áp dụng mô hình kiến trúc cơ sở dữ liệu kép:

- **MySQL 8.0 (Nghiệp vụ cốt lõi):** Quản lý người dùng, lớp học, ngân hàng câu hỏi, bài tập, kỳ thi, ca thi, bài nộp, điểm, phân công phúc khảo và phân quyền (RBAC).
- **SQL Server 2022 Sandbox:** Môi trường thực thi riêng cho mã SQL của sinh viên (DDL, DML, Trigger và câu truy vấn), tách theo từng schema để cách ly dữ liệu.

```
                  [React Frontend (Vite)]
                  http://localhost:5173
                           │
                           │ RESTful JSON API (/api/*)
                           ▼
             ┌───────────────────────────┐
             │  PHP Backend (Laravel 11) │
             │  http://localhost:8000    │
             └──────┬─────────────┬──────┘
                    │             │
       ┌────────────▼──┐    ┌─────▼─────────────────┐
       │  MySQL 8.0    │    │  SQL Server 2022      │
       │  (Nghiệp vụ)  │    │  (Sandbox luyện & thi)│
       └───────────────┘    └───────────────────────┘
```

---

## 📁 Cấu Trúc Thư Mục Dự Án

```text
iSQL/
├── backend/            # Ứng dụng Backend Laravel 11 API
│   ├── app/            # Controllers, Models, Services, Middleware
│   ├── config/         # Cấu hình Laravel (database, cache, mail, Sanctum...)
│   ├── database/       # Migrations, Seeders, Factories
│   ├── routes/         # Định tuyến API (api.php, admin.php, teacher.php, student.php...)
│   ├── tests/          # Bộ kiểm thử tự động PHPUnit (Backend)
│   └── .env.example    # Mẫu biến môi trường Backend
├── frontend/           # Ứng dụng Web React + TypeScript + Vite
│   ├── src/            # Mã nguồn giao diện (Admin, Office, Teacher, Student)
│   ├── tests/          # Bộ kiểm thử Frontend
│   ├── package.json    # Thư viện & scripts npm
│   └── vite.config.ts  # Cấu hình Vite & proxy /api -> http://127.0.0.1:8000
├── docker/             # Dockerfile, docker-compose.yml, nginx.conf
└── README.md
```

---

## 📋 Yêu Cầu Hệ Thống

Trước khi cài đặt, máy của bạn cần có:
- **Docker & Docker Compose** (khuyên dùng Docker Desktop bản mới nhất)
- **Node.js** `>= 18` (khuyên dùng Node.js 20 LTS) và `npm`
- **Git**

---

## 🚀 Hướng Dẫn Cài Đặt & Khởi Chạy Hệ Thống

### Phần 1: Khởi Chạy Backend & Database (Docker)

Toàn bộ dịch vụ Backend, MySQL, SQL Server, Redis và phpMyAdmin đã được đóng gói sẵn trong Docker.

#### Bước 1: Clone dự án và tạo file `backend/.env`

```bash
git clone https://github.com/GiaKhangCode/iSQL.git
cd iSQL
```

Sao chép file `backend/.env.example` thành `backend/.env`:

```bash
# Trên Windows (PowerShell / CMD):
copy backend\.env.example backend\.env

# Hoặc trên Linux / macOS:
cp backend/.env.example backend/.env
```

> 💡 **Lưu ý về `.env`:**
> - Khi chạy bằng Docker, các thông số kết nối MySQL, SQL Server và Redis (`DB_HOST=mysql`, `DB_PASSWORD=root`, `SQLSRV_HOST=mssql`, `REDIS_HOST=redis`,...) lấy từ `docker/docker-compose.yml` và ghi đè giá trị trong `.env`.
> - Giữ `CACHE_STORE=redis` như trong file mẫu.
> - Nếu chưa cấu hình Gmail App Password để gửi mã OTP qua email, có thể đặt tạm `MAIL_MAILER=log` để xem mã trong `backend/storage/logs/laravel.log`.
>   Kiểm tra cấu hình gửi thư thật: `docker exec isql_php php artisan mail:test <email>`.

#### Bước 2: Khởi động các containers Docker

```bash
docker compose -f docker/docker-compose.yml up -d --build
```

Lệnh này sẽ khởi tạo 9 containers:
1. `isql_php`: PHP 8.3-FPM tích hợp `pdo_mysql`, `pdo_sqlsrv`, `sqlsrv`, `redis`; tối đa 20 tiến trình (`docker/php-fpm-pool.conf`).
2. `isql_nginx`: Web Server Nginx lắng nghe tại cổng `8000`.
3. `isql_mysql`: CSDL MySQL 8.0 lắng nghe tại cổng `3306`.
4. `isql_redis`: Bộ nhớ đệm (cache) của ứng dụng, cổng `6379`.
5. `isql_phpmyadmin`: Giao diện quản trị MySQL lắng nghe tại cổng `8080`.
6. `isql_mssql`: Microsoft SQL Server 2022 (Sandbox thực thi & chấm bài SQL), cổng `1433`.
7. `isql_mssql_init`: chạy một lần rồi thoát, tạo database `sql_practice`, login và thủ tục cô lập sandbox (`docker/mssql/init-app-login.sql`).
8. `isql_mssql_watchdog`: hủy phiên SQL của người dùng chạy quá lâu (`docker/mssql/watchdog.sql`).

9. `isql_queue`: worker chấm bài đã nộp (hàng đợi `grading` trên Redis) và tạo tài khoản khi import CSV (hàng đợi `imports`, chỉ chạy khi `grading` trống), dùng chung image với `isql_php`.

**`vendor` nằm trong volume `isql_vendor`** (đọc qua ổ gắn từ Windows làm mỗi request mất vài giây). Container không dùng thư mục `backend/vendor` trên máy: luôn chạy composer bằng `docker exec isql_php composer ...`; sau khi kéo mã có `composer.lock` mới thì chạy `composer install` trong container rồi `docker restart isql_queue`. Thư mục trên máy (nếu có, cho IDE) không tự cập nhật theo. Lần dựng đầu tiên, `isql_queue` khởi động lại liên tục cho tới khi cài xong thư viện.

**Chấm bài.** Nộp cả bài (bài thi, bài tập) chỉ đóng lượt làm rồi đưa vào hàng đợi; điểm xuất hiện sau khi worker chấm xong. Nộp từng câu và nút "Chạy" vẫn trả kết quả ngay.

- Cần chạy `php artisan migrate` (cột `grading_status`, `grading_error` của `activity_attempts`).
- Worker nạp code một lần: sửa code backend thì chạy `docker restart isql_queue`.
- Chạy không dùng Docker: `php artisan queue:work redis --queue=grading,imports --timeout=600`, đặt `REDIS_QUEUE_RETRY_AFTER=900`.
- Đổi lệnh worker trong `docker/docker-compose.yml` (ví dụ thêm hàng đợi) thì phải tạo lại container: `docker compose -f docker/docker-compose.yml up -d queue` (`docker restart` giữ lệnh cũ).

**Import tài khoản từ CSV.** Băm mật khẩu tốn khoảng 0,2 giây mỗi dòng nên không làm trong request (1000 dòng vượt giới hạn 30 giây của PHP).

- `POST /api/admin/users/import` kiểm tra cả file ngay (lỗi từng dòng, kể cả vai trò sai, trả 422 kèm `row_N`), rồi trả 202 kèm `id`.
- `ImportUsersJob` trên hàng đợi `imports` băm từng phần 25 dòng, mỗi phần một job (job chấm bài được chen vào giữa); phần cuối tạo tất cả tài khoản trong một transaction, có lỗi thì không tạo ai.
- `GET /api/admin/users/import/{id}` trả tiến độ `queued → running → saving → done | failed` (giữ 1 ngày trong cache, chỉ người import xem được). Giao diện hỏi lại mỗi giây.
- Dữ liệu job chứa mật khẩu thô nên được mã hóa bằng `APP_KEY` khi nằm trong Redis.
- Kết quả đáp án của câu DDL, DML, trigger được lưu 1 ngày trong cache và tự đổi khi sửa câu hỏi. Script dùng `GETDATE`, `NEWID`, `RAND`... không được lưu. Đổi cách chấm trong code thì tăng `REFERENCE_CACHE_VERSION`.
- Lượt chấm lỗi hoặc bị kẹt: `php artisan grading:retry` (lỗi nằm ở cột `grading_error`).
- Mỗi lúc chỉ **một** lượt chạy SQL trong sandbox (khóa chung `SandboxLock`), để các lượt không khóa lẫn nhau và bị chấm sai. Không đủ chỗ trong `SQLSRV_LOCK_WAIT` giây (mặc định 20) thì trả 503.

#### Bước 3: Cài đặt thư viện PHP (Composer)

```bash
docker exec isql_php composer install
```

#### Bước 4: Khởi tạo App Key, chạy Migration & Seed dữ liệu nền

```bash
# 1. Tạo khóa mã hóa ứng dụng Laravel
docker exec isql_php php artisan key:generate

# 2. Chạy migration tạo toàn bộ bảng CSDL
docker exec -u www-data isql_php php artisan migrate

# 3. Nạp dữ liệu nền: vai trò & quyền, tài khoản demo, 10 lớp IT004, chủ đề, 2 CSDL mẫu trong thư viện
docker exec -u www-data isql_php php artisan db:seed
```

> 💡 Chạy `artisan` với `-u www-data` để file `storage/logs/laravel.log` không bị tạo bằng quyền `root` (khi đó PHP-FPM không ghi được log).

#### Bước 5 (tùy chọn): Nạp dữ liệu thực hành & thi mẫu

Bước 4 chưa tạo bài toán hay bài tập nào. Để có dữ liệu dùng thử, chạy **đúng thứ tự** sau:

```bash
# 2 lớp thực hành IT004.O21.1 / .2, mỗi lớp 12 sinh viên (<mssv>@gm.uit.edu.vn, mật khẩu password123)
docker exec -u www-data isql_php php artisan db:seed --class=UitPracticeClassSeeder

# 4 CSDL trong thư viện: QLBH, QLGV, QLPT, QLKB
docker exec -u www-data isql_php php artisan db:seed --class=UitDatabaseLibrarySeeder

# 4 bài toán tương ứng (DDL, DML, Trigger, DQL)
docker exec -u www-data isql_php php artisan db:seed --class=UitProblemSeeder

# 1 kỳ thi cuối kỳ trên QLPT: 4 mã đề, 2 ca thi trong ngày chạy lệnh
docker exec -u www-data isql_php php artisan db:seed --class=UitExaminationSeeder
```

> ⚠️ Sau bước này **không chạy lại `db:seed`**: `ClassSeeder` xóa mọi lớp ngoài 10 lớp của nó, gồm cả 2 lớp `IT004.O21.*` cùng danh sách sinh viên và liên kết bài giao.

> ⚠️ **Đã có database tạo từ bộ migration cũ (trước 26/11/2026)?** Bộ migration đã được gộp lại thành mỗi bảng một file (`database/migrations/2026_01_01_*`), nên `php artisan migrate` trên database cũ sẽ báo "table already exists". Hãy tạo lại database (**mất toàn bộ dữ liệu dev đang có**), rồi chạy lại Bước 5 nếu cần:
>
> ```bash
> docker exec -u www-data isql_php php artisan migrate:fresh --seed
> ```
>
> Thay đổi cấu trúc về sau: thêm file migration mới có ngày hiện tại, không sửa các file `2026_01_01_*` đã dùng chung.

---

### Phần 2: Khởi Chạy Frontend (React + Vite)

Mở một terminal mới tại thư mục gốc `iSQL`:

```bash
cd frontend
npm install
npm run dev
```

Mặc định Frontend chạy tại **[http://localhost:5173](http://localhost:5173)** và tự động proxy toàn bộ request `/api/*` sang Backend tại `http://127.0.0.1:8000` (cấu hình trong `frontend/vite.config.ts`).

> 💡 Nếu Backend chạy ở địa chỉ/cổng khác, bạn có thể tạo file `frontend/.env.local` với nội dung:
> ```env
> SQLUIT_API_TARGET=http://127.0.0.1:8000
> ```

Để build bản production cho Frontend:

```bash
cd frontend
npm run build
```

---

### Phần 3: Chạy Kiểm Thử Tự Động (Automated Testing)

* **Kiểm thử Backend (PHPUnit):**
  ```bash
  docker exec -u www-data isql_php php artisan test
  ```
  Test chạy trên **database MySQL đang cấu hình trong môi trường dev** (dữ liệu được rollback sau mỗi test); một số test cần SQL Server đang hoạt động.

* **Kiểm thử Frontend:**
  ```bash
  cd frontend
  npm test                       # kiểm tra kiểu TypeScript và một nhóm test chính
  node tests/<tên>.test.mjs      # chạy riêng từng file test khác
  npm run test:ci                # như CI: chạy mọi file test, bỏ qua danh sách lỗi đã biết
  ```
  `tests/known-failing.txt` liệt kê các test đang lỗi từ trước; sửa được file nào thì xóa dòng đó.

* **CI (GitHub Actions, `.github/workflows/ci.yml`)** chạy cho mỗi pull request và mỗi lần push vào `main`:
  frontend (kiểm tra kiểu, build, test), backend (dựng database mới, seed, chạy toàn bộ test với MySQL, Redis và
  SQL Server thật) và build image production.

---

## 🌐 Các Cổng Dịch Vụ & Địa Chỉ Truy Cập

| Dịch vụ               | URL / Địa chỉ                                  | Thông tin đăng nhập / Ghi chú                                                          |
| :-------------------- | :--------------------------------------------- | :------------------------------------------------------------------------------------- |
| **Frontend Web App**  | [http://localhost:5173](http://localhost:5173) | Giao diện người dùng chính (React + Vite)                                              |
| **Backend REST API**  | [http://localhost:8000](http://localhost:8000) | Gốc API của Nginx (VD: `http://localhost:8000/api/auth/me`)                            |
| **phpMyAdmin**        | [http://localhost:8080](http://localhost:8080) | Server: `mysql` \| User: `root` \| Password: `root`                                    |
| **MySQL 8.0**         | `localhost:3306`                               | User: `root` \| Password: `root` \| Database: `sql_uit`                                |
| **SQL Server 2022**   | `localhost:1433`                               | Quản trị: `sa` \| `YourSecurePassword123!`. Ứng dụng: `isql_app` \| Database: `sql_practice` (Sandbox) |
| **Redis**             | `localhost:6379`                               | Cache                                                                                  |

Các cổng 8000, 8080, 3306, 1433 và 6379 chỉ nhận kết nối từ chính máy chạy Docker (`127.0.0.1`).

Database `sql_practice` và login `isql_app` do service `mssql-init` tạo mỗi khi khởi động (script `docker/mssql/init-app-login.sql`). Đổi mật khẩu bằng biến môi trường `SQLSRV_APP_PASSWORD` trước khi chạy `docker compose`.

SQL do người dùng viết không chạy bằng `isql_app`: mỗi schema sandbox có một user riêng chỉ có quyền trên schema đó, được tạo bởi các thủ tục có chữ ký trong cùng script. **Sau khi cập nhật mã, phải chạy lại script** (`docker compose -f docker/docker-compose.yml up -d mssql-init mssql-watchdog`), nếu không chức năng chạy SQL sẽ lỗi.

Kiểm tra cô lập sandbox (dựng database tạm bằng chính script trên, không đụng `sql_practice`), chạy sau mỗi lần sửa script hoặc `SandboxExecutor`:

```bash
# Git Bash / Linux, trong thư mục iSQL/
docker exec -i -u www-data -e SA_PASSWORD='YourSecurePassword123!' isql_php php scripts/sandbox_attacks.php < docker/mssql/init-app-login.sql
```

Service `mssql-watchdog` (`docker/mssql/watchdog.sql`) hủy phiên SQL của người dùng chạy quá 45 giây, vì thời gian chờ của ứng dụng không ngắt được mọi vòng lặp. Mật khẩu đặt bằng `SQLSRV_WATCHDOG_PASSWORD`. Chạy SQL Server ngoài Docker Compose thì phải tự chạy script này.

---

## 🔑 Tài Khoản Demo Mặc Định

Sau khi chạy `db:seed`, đăng nhập tại [http://localhost:5173](http://localhost:5173) bằng các tài khoản sau (quyền theo vai trò mặc định):

| Vai trò                              | Email                   | Mật khẩu      | Chức năng                                                                                                           |
| :----------------------------------- | :---------------------- | :------------ | :------------------------------------------------------------------------------------------------------------------ |
| **Admin**                            | `admin@uit.edu.vn`      | `password123` | Tổng quan hệ thống, người dùng, môn học & lớp, vai trò & phân quyền                                                 |
| **Giảng viên**                       | `teacher@uit.edu.vn`    | `password123` | Bài toán, thư viện CSDL, bài tập, lớp phụ trách, coi thi, chấm bài, thống kê lớp, chấm phúc khảo; luyện tập SQL    |
| **Giáo vụ khoa**                     | `gvk@uit.edu.vn`        | `12345678`    | Kỳ thi & ca thi, cấp tài khoản thi, kết quả thi, phân công phúc khảo, thống kê khoa, giao bài tập                   |
| **Sinh viên** (lớp `IT004.R11.1`)    | `student@gm.uit.edu.vn` | `password123` | Luyện tập SQL, làm bài tập và bài thi, xem bài đã nộp và kết quả                                                    |

Vai trò **Trưởng bộ môn** được tạo sẵn nhưng chưa gán cho tài khoản demo nào. Yêu cầu phúc khảo được sinh viên nộp trên [cổng sinh viên UIT](https://portal.uit.edu.vn/sinh-vien/phuc-khao); trong iSQL, giáo vụ phân công người chấm phúc khảo.

---

## 🛡️ Hệ Thống Phân Quyền (RBAC theo capability)

Một **vai trò** là tập các mã quyền (`practice.solve`, `problem.create`, `assignment.create`, `results.grade`, `class.manage`, `user.manage`, `access.manage`...). Một người có thể giữ nhiều vai trò; quyền hiệu lực = hợp các vai trò + quyền gán trực tiếp. Không có vai trò nào tự có mọi quyền: vai trò **Admin** mặc định chỉ có 4 quyền (`system.overview`, `user.manage`, `class.manage`, `access.manage`) và sửa được như mọi vai trò khác. Quyền `sandbox.cleanup` (dọn schema bài làm trên SQL Server ở trang Tổng quan, khi kết thúc học phần) không thuộc vai trò mặc định nào: tick cho vai trò cần dùng trên trang Vai trò. Mỗi vai trò là một **khu vực giao diện**: ô chuyển khu vực liệt kê các vai trò người dùng giữ, thanh điều hướng của khu vực gồm các tab mà quyền của vai trò đó mở ra, xem `GET /api/auth/permissions` (`roles`). Quản trị vai trò qua `/api/admin/access*` (trang **Vai trò** của quản trị viên).

### Quy tắc tạo tài khoản
- **Không có tự đăng ký.** Quản trị viên tạo tài khoản ở trang Người dùng (tạo từng người hoặc nhập CSV). Tài khoản sinh viên tự nhận vai trò mặc định **Sinh viên**.
- Trạng thái tài khoản chỉ có `Active` và `Inactive`.
- **Tài khoản thi** là tài khoản tạm do giáo vụ cấp cho từng ca thi, đăng nhập ở cùng trang đăng nhập.

---

## 📡 Danh Mục API Endpoints Chính

- `/api/auth/*`: Đăng nhập, đăng xuất (`/logout`, `/logout-all`), quên mật khẩu qua OTP email (mã 6 số, hạn 15 phút, 5 lần thử, mỗi email chỉ giữ mã mới nhất; `php artisan auth:prune-reset-codes` dọn mã hết hạn), thông tin cá nhân (`/me`), quyền hiệu lực, vai trò (khu vực) và quyền gán riêng (`/permissions`).

> 🔐 **Token đăng nhập:** `POST /api/auth/login` (và đăng nhập tài khoản thi) không trả token trong JSON mà đặt cookie
> `isql_token` (HttpOnly, SameSite=Lax, path `/api`, Secure theo `SESSION_SECURE_COOKIE`), nên JavaScript không đọc được.
> Trình duyệt tự gửi cookie khi gọi `/api` cùng origin; request thay đổi dữ liệu dùng cookie phải có `Origin`/`Referer`
> nằm trong `CORS_ALLOWED_ORIGINS` hoặc `APP_URL`. Token hết hạn sau `SANCTUM_EXPIRATION` phút (mặc định 7 ngày; tài khoản
> thi 8 giờ). `POST /api/auth/logout` thu hồi token của thiết bị hiện tại và xóa cookie. Công cụ như Postman có thể dùng
> cookie jar, hoặc gửi `Authorization: Bearer <token>` như trước.
- `/api/admin/users/*`: Quản lý người dùng, nhập danh sách qua CSV (chạy nền, xem mục Import tài khoản ở trên), đặt lại mật khẩu sinh viên.
- `/api/admin/classes/*`, `/api/admin/courses`, `/api/admin/terms`: Lớp học, phân công giảng viên, danh sách sinh viên, danh mục môn học và học kỳ.
- `/api/admin/overview/*` & `/api/admin/sandbox`: Tổng quan hệ thống và dọn schema bài làm.
- `/api/admin/access*`: Quản trị vai trò, quyền và gán vai trò cho tài khoản.
- `/api/exercise-tags` & `/api/admin/exercise-tags`: Thẻ phân loại câu hỏi.
- `/api/teacher/classes/*`: Giảng viên xem lớp, danh sách sinh viên và đặt lại mật khẩu sinh viên trong lớp.
- `/api/teacher/database-library/*`: Thư viện cơ sở dữ liệu mẫu.
- `/api/teacher/statistics` & `/api/office/statistics`: Thống kê lớp và thống kê khoa.
- `/api/student/*`: Dashboard tiến độ, hồ sơ, tùy chọn, bài tập, lượt làm bài, lớp đang học, database cá nhân.
- `/api/problems/*`: Ngân hàng bài toán SQL (CRUD, chạy thử, nộp bài và chấm).
- `/api/assignments/*`: Quản lý bài tập và đối tượng được giao.
- `/api/examinations/*`: Kỳ thi, ca thi, cấp và xuất tài khoản thi.
- `/api/exam-sessions/*`: Lập kế hoạch ca thi và **sandbox phòng thi SQL Server** (khởi tạo schema, chạy DDL/DML/truy vấn, nộp bài).
- `/api/exam-auth/*`, `/api/exam-admission/*`, `/api/proctor/*`: Đăng nhập tài khoản thi, mở khóa bài thi, coi thi.
- `/api/submissions/*` & `/api/regrade-assignments/*`: Lịch sử nộp bài, chấm bài và phân công phúc khảo.
- `/api/notifications/*`: Thông báo (chuông).

---

## 👥 Đội Ngũ Phát Triển

**Nhóm Kỵ Sĩ Mùa Xuân — lớp IS207.R11**

Dự án được xây dựng phục vụ công tác giảng dạy & thực hành môn Cơ sở dữ liệu tại **Trường Đại học Công nghệ Thông tin — ĐHQG-HCM (UIT)**.
