# Mô hình bảo mật — Dashboard Factory

Áp dụng cho `dashboard-factory-be` và `dashboard-fe`. Rút từ code và docs ngày 24/12/2026.
File nằm trên GitHub: **không** ghi vào đây lỗ hổng đang mở, cách khai thác, khoá, địa chỉ nội bộ hay dữ liệu khách.
Phát hiện lỗ hổng thì báo riêng cho chủ dự án.

## 1. Tài sản cần bảo vệ

| Tài sản | Vì sao quan trọng |
| --- | --- |
| Số liệu sản xuất (ca, sản lượng giờ, KPI, tồn, chất lượng, issue) | Xưởng ra quyết định theo số này; sai hoặc bị sửa là điều hành sai |
| Dữ liệu nhân viên (tài khoản, email, điện thoại, ngày sinh, năng suất theo người) | Dữ liệu cá nhân |
| Dữ liệu đơn hàng lấy từ fplatform | Dữ liệu kinh doanh của hệ khác, có thể gắn với khách |
| Vai trò, quyền, phạm vi bộ phận | Quyết định ai xem và sửa được gì |
| Token Passport, khoá ký, client secret, `APP_KEY` | Lộ là giả mạo được người dùng |
| Thông tin kết nối fplatform, DB, Redis | Mở đường sang hệ khác |
| Audit log, request log | Bằng chứng khi có sự cố; có thể chứa dữ liệu cá nhân |

## 2. Ai được tin tới đâu

| Bên | Mức tin |
| --- | --- |
| Khách không đăng nhập | Không tin. Chỉ được gọi endpoint chủ ý công khai |
| Người dùng đăng nhập (viewer, TV xưởng) | Chỉ những gì permission và phạm vi bộ phận cho phép |
| Lead, trợ lý | Sửa được phần việc có permission, trong bộ phận được giao |
| Người quản lý tài khoản, vai trò (`users.*`, `roles.*`) | Tin cao, thao tác phải có audit log |
| Admin (`admin`) | Tin hoàn toàn trong ứng dụng: `Gate::before` cho qua mọi quyền |
| fplatform | Tin là nguồn số liệu, không tin về độ sẵn sàng hay định dạng |
| Frontend | Không tin. Ẩn nút hay chặn route ở FE chỉ là trải nghiệm |

## 3. Ranh giới tin cậy

- **Trình duyệt -> API:** HTTPS; Bearer token Passport (password grant qua proxy, client secret chỉ ở server). Mọi input đi qua Form Request. CORS theo danh sách origin cấu hình.
- **API -> fplatform:** kết nối DB riêng, chỉ đọc theo thiết kế code. Lỗi bên đó không được làm sập API hay nghẽn queue.
- **Instance FLS <-> PD:** cùng code, khác env, DB, khoá và Redis prefix. Tài khoản, token bên này không có giá trị bên kia.
- **Reverb/WebSocket:** có cấu hình nhưng chưa có event broadcast hay channel nào. Thêm channel là thêm ranh giới mới: phải có hàm phân quyền riêng.
- **Admin và viewer:** API kiểm permission trên từng request, phạm vi bộ phận qua `DepartmentScope`.
- **Horizon, Telescope:** chỉ phiên web có vai trò admin (trừ môi trường `local`).

## 4. Bất biến luôn phải đúng

- **S1.** Mọi route ghi dữ liệu có `auth:api` và Form Request kiểm permission. Không có route ghi nào ẩn danh, trừ nhóm đăng nhập, làm mới token, đăng ký, đặt lại mật khẩu; nhóm này luôn có throttle.
- **S2.** Quyền quyết định ở backend. FE thiếu kiểm tra không được dẫn tới lộ hay sửa dữ liệu.
- **S3.** Đọc hoặc sửa dữ liệu theo bộ phận phải qua `DepartmentScope`. `department_ids` là `NULL` = toàn xưởng, `[]` = không có gì.
- **S4.** Cache của response có phạm vi phải mang phạm vi đó trong khoá, hoặc kiểm phạm vi trước khi trả cache.
- **S5.** Người dùng không tự cấp thêm quyền cho mình. `status`, `role_ids`, permission chỉ đổi được khi có quyền quản lý tương ứng.
- **S6.** Octane giữ tiến trình lâu: không để dữ liệu người dùng hay quyền trong biến static hoặc singleton vượt quá một request.
- **S7.** Refresh token xoay sau mỗi lần dùng; FE chỉ refresh qua `refreshSession()`. Token, mật khẩu, secret không vào log, URL hay repo.
- **S8.** fplatform chỉ SELECT, tham số luôn bind. Xưởng lấy từ cấu hình server, không lấy từ input.
- **S9.** Production chạy `APP_ENV=production`, `APP_DEBUG=false`, không cài gói dev; không dùng tài khoản hay mật khẩu mẫu của seeder.

## 5. Chấp nhận không phòng thủ

Đừng thêm code cho các trường hợp sau nếu chủ dự án chưa yêu cầu:

- Admin cố ý phá hoại, hoặc người đã có quyền shell/DB trên server.
- fplatform trả số sai: ta hiển thị theo nguồn, không tự đối soát.
- Người đứng trong xưởng đọc hoặc chụp màn hình TV.
- Tấn công từ chối dịch vụ quy mô lớn: ở tầng ứng dụng chỉ có throttle.
- XSS đọc được token: FE giữ token trong cookie mà JavaScript đọc được để các tab dùng chung. Vì vậy không render HTML thô từ dữ liệu.

## 6. CẦN XÁC NHẬN (chủ dự án quyết)

1. **CẦN XÁC NHẬN:** README ghi một số endpoint GET cho TV là công khai, còn FE bắt đăng nhập ở mọi màn. Endpoint số liệu có tiếp tục công khai không?
2. **CẦN XÁC NHẬN:** Chính sách tạo tài khoản: tự đăng ký hay chỉ admin tạo?
3. **CẦN XÁC NHẬN:** Quy tắc gán vai trò admin và các vai trò quản lý.
