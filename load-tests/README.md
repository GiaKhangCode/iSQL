# Đo tải iSQL bằng k6

Chỉ chạy trên máy dev. Kịch bản ghi dữ liệu tạm vào MySQL và sandbox SQL Server, nên dump MySQL trước.
k6 chạy bằng image `grafana/k6` trong mạng `docker_isql_network`, gọi thẳng `http://nginx`.

Cần bài thi mẫu do `UitExaminationSeeder` tạo (hằng `TEMPLATE` trong `backend/scripts/loadtest_data.php`).

## Chạy (Git Bash, từ `iSQL/`)

```bash
docker exec -u www-data isql_php php scripts/loadtest_data.php count > truoc.txt
docker exec -u www-data isql_php php scripts/loadtest_data.php setup 20

cd load-tests
bash run.sh single SCENARIO=single                    # 1 người, từng loại request
bash run.sh poll12 SCENARIO=poll RATE=12 DURATION=60s # hỏi định kỳ, 12 request/giây
bash run.sh run10  SCENARIO=run VUS=10 DURATION=60s   # 10 người chạy SQL liên tục
bash run.sh exam10 SCENARIO=exam VUS=10 DURATION=90s  # 10 người đang thi
bash run.sh sub5   SCENARIO=submit VUS=5              # 5 người nộp cùng lúc
cd ..

# Chờ worker chấm xong rồi xem điểm (bắt buộc sau lượt nộp bài):
docker exec -u www-data isql_php php scripts/loadtest_data.php report
# Trước mỗi lần đo nộp bài tiếp theo:
docker exec -u www-data isql_php php scripts/loadtest_data.php reset
# Đo xong:
docker exec -u www-data isql_php php scripts/loadtest_data.php cleanup
docker exec -u www-data isql_php php scripts/loadtest_data.php count | diff truoc.txt -
```

`OFFSET=n` bỏ qua n tài khoản đầu (dùng để nộp riêng từng mã đề). Kết quả nằm trong `results/`.

## Đọc kết quả

- Kịch bản nộp bài: câu trả lời là đáp án của giảng viên, nên **điểm đúng là 10**. Kiểm tra bảng `submissions` và
  `workspace_submission_results`; HTTP 200 chưa đủ để kết luận đạt.
- `dropped_iterations`: k6 không gửi kịp vì máy chủ trả lời quá chậm.
- `poll` và `exam` mô phỏng sinh viên đang thi: trạng thái mỗi 2,5 giây, lượt làm mỗi 5 giây, thông báo mỗi 30 giây
  (khoảng 0,63 request/giây/người).
