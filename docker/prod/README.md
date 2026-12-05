# Triển khai production

Một máy chủ Linux **x86_64** chạy Docker (SQL Server không chạy trên ARM). Gợi ý cho khoảng 30 người cùng lúc:
4 vCPU, 16 GB RAM, ổ SSD 64 GB trở lên.

| Thành phần | Vai trò |
|---|---|
| `web` | Caddy: phục vụ frontend đã build, chuyển `/api` cho PHP, tự xin chứng chỉ HTTPS |
| `php`, `queue` | Cùng image chứa sẵn mã; `queue` chấm bài đã nộp và tạo tài khoản khi import CSV (hàng đợi `grading`, rồi `imports`) |
| `migrate` | Chạy một lần mỗi lần triển khai: cập nhật bảng MySQL, tạo vai trò và quản trị viên đầu tiên |
| `mysql`, `redis`, `mssql` | Dữ liệu; không mở cổng ra ngoài |
| `mssql-init`, `mssql-watchdog` | Cô lập sandbox và hủy phiên SQL chạy quá lâu |

Khác môi trường dev (`docker/docker-compose.yml`): không có phpMyAdmin, không mở cổng database, mã không gắn từ máy chủ,
và **không có tài khoản demo**. Đừng chạy `db:seed` hay các seeder `Uit*` trên máy chủ công khai: chúng tạo tài khoản
với mật khẩu ghi sẵn trong mã.

## Lần đầu

1. Trên Azure: mở cổng **80** và **443** (Network security group); cổng 22 chỉ cho địa chỉ IP của bạn. Đặt
   *DNS name label* cho IP công khai để có tên miền dạng `<tên>.<vùng>.cloudapp.azure.com`.
2. Cài Docker Engine và plugin Compose theo <https://docs.docker.com/engine/install/ubuntu/>.
3. Máy dưới 16 GB nên thêm swap (build image tốn bộ nhớ):
   ```bash
   sudo fallocate -l 4G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile
   echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
   ```
4. Lấy mã và cấu hình:
   ```bash
   git clone <địa chỉ repo> isql && cd isql
   cp docker/prod/.env.example docker/prod/.env
   chmod 600 docker/prod/.env
   nano docker/prod/.env
   ```
5. Khởi động:
   ```bash
   bash docker/prod/deploy.sh
   ```
6. Đăng nhập bằng `ADMIN_EMAIL`, đổi mật khẩu, rồi xóa `ADMIN_EMAIL` và `ADMIN_PASSWORD` khỏi `.env`.
7. Cấu hình gửi thư (`MAIL_MAILER=smtp`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`) rồi chạy `mail:test` (bảng
   Vận hành). Để mặc định `MAIL_MAILER=log` thì trang Quên mật khẩu vẫn báo "đã gửi mã" nhưng không ai nhận được thư.

Quản trị viên chỉ có 4 quyền (tổng quan, người dùng, lớp, vai trò). Tạo tài khoản giảng viên và giáo vụ khoa trên trang
Người dùng rồi gán vai trò tương ứng.

## Cập nhật phiên bản

```bash
bash docker/prod/backup.sh
git pull --ff-only
bash docker/prod/deploy.sh
```

Mỗi lần triển khai, `migrate` cũng xóa token đăng nhập đã hết hạn (`sanctum:prune-expired`); production không chạy
`schedule:run` nên đây là lúc dọn duy nhất. Token hết hạn sau `SANCTUM_EXPIRATION` phút (mặc định 7 ngày, tài khoản thi
8 giờ). Bản cập nhật chuyển token sang cookie HttpOnly bắt mọi người đăng nhập lại một lần.

Không cập nhật trong lúc đang thi. Sửa `docker/mssql/init-app-login.sql` thì `deploy.sh` cũng chạy lại `mssql-init`.

## Vận hành

Đặt tên tắt cho gọn: `alias dc='docker compose -f docker/docker-compose.prod.yml --env-file docker/prod/.env'`

| Việc | Lệnh |
|---|---|
| Xem trạng thái | `dc ps` |
| Xem log | `dc logs -f --tail 100 php queue` |
| Chấm lại lượt lỗi hoặc bị kẹt | `dc exec -u www-data php php artisan grading:retry` |
| Thử gửi thư OTP | `dc exec -u www-data php php artisan mail:test <email>` |
| Xóa mã quên mật khẩu hết hạn | `dc exec -u www-data php php artisan auth:prune-reset-codes` (cũng chạy sau mỗi `migrate`) |
| Sao lưu | `bash docker/prod/backup.sh` |
| Sao lưu hằng ngày lúc 02:00 | `crontab -e`: `0 2 * * * cd ~/isql && bash docker/prod/backup.sh >> ~/isql-backup.log 2>&1` |

File sao lưu nằm trên cùng máy chủ; nên định kỳ chép ra nơi khác.

**Khôi phục MySQL** (ghi đè dữ liệu hiện tại):

```bash
gunzip -c mysql-<ngày>.sql.gz | dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot sql_uit'
```

## Trước buổi thi

- Máy dòng B của Azure tích điểm CPU: bật máy trước ít nhất 2 giờ.
- Đăng nhập thử bằng một tài khoản thi, chạy một câu, nộp một bài và xem điểm.
- `dc ps` thấy `queue` đang chạy.
- Tránh import danh sách tài khoản lớn trong giờ thi: worker vẫn ưu tiên chấm bài, nhưng mỗi phần import chiếm worker vài giây.

## Giới hạn đã biết

- Mỗi lúc chỉ một lượt chạy SQL trong sandbox: chấm bài tuần tự (khoảng 8 giây một bài trên máy dev 4 nhân), một script
  chậm làm người khác phải chờ.
- Bản SQL Server mặc định là Express (miễn phí): bộ đệm khoảng 1,4 GB, tối đa 4 nhân, database 10 GB.
- `.env` chứa mọi mật khẩu; ai vào được máy chủ với quyền Docker đều đọc được.
- Đổi mật khẩu MySQL hoặc `sa` trong `.env` sau lần chạy đầu **không** đổi mật khẩu đã lưu trong volume.
