# Meta Admin — دليل التعديلات للفرونت إند (Frontend Integration Guide)

## ملخص التعديلات
تمت إضافة نوع باقة جديد مخصص لتأكيد طلبات المتاجر عبر واتساب (`confirmation_order`) مع فصل رصيدها وتواريخها في `whats_items` (`order_msg`, `order_start_date`, `order_end_date`) عن رصيد الرسائل العادي (`msg_number`) ورصيد التمبلت الدعائي (`t_msg_number`).

---

## 1. إدارة الباقات (Packages CRUD)

### أ. إنشاء باقة جديدة
- **Endpoint**: `POST /api/admin/packages`
- **Headers**:
  - `Authorization: Bearer <admin_token>`
  - `Accept: application/json`
  - `Content-Type: application/json`
- **Body**:
  ```json
  {
    "name": {
      "ar": "باقة تأكيد الطلبات",
      "en": "Order Confirmation Package"
    },
    "type": "confirmation_order",
    "msg_number": 500,
    "price": 300,
    "months": 1,
    "discount_id": null,
    "tax_id": null
  }
  ```
- **ملاحظة التعديل**:
  - حقل `type` يقبل الآن القيمة الجديدة `confirmation_order` بجانب: `whats`, `face`, `all`, `instagram`, `telegram`, `tiktok`.
  - يجب إضافة خيار `confirmation_order` في الـ Dropdown / Select الخاص بنوع الباقة في شاشة إضافة وتعديل الباقة، وكذلك في فلتر الباقات (`GET /api/admin/packages?type=confirmation_order`).

### ب. تعديل باقة
- **Endpoint**: `PUT /api/admin/packages/{package_id}` (أو `PATCH`)
- **Headers**: نفس الـ Headers بالأعلى.
- **Body**: نفس الحقول، مع إمكانية إرسال `type: "confirmation_order"`.

---

## 2. تفعيل/الموافقة على طلب اشتراك (Approve Order)
- **Endpoint**: `POST /api/admin/orders/{order_id}/approve`
- **Headers**:
  - `Authorization: Bearer <admin_token>`
  - `Accept: application/json`
- **Params**:
  - `order_id` (path param): رقم الطلب.
- **Body** (اختياري لبيانات الواتساب):
  ```json
  {
    "ai_context": "...",
    "website_url": "https://store.example.com"
  }
  ```
- **Response (`200 OK`)**:
  عندما تكون الباقة من نوع `confirmation_order`، يعود الـ `data` متضمناً الحقول الجديدة دون المساس بـ `msg_number` أو `t_msg_number`:
  ```json
  {
    "status": true,
    "message": "Order approved successfully.",
    "data": {
      "whats_item_id": 12,
      "phone": "201000000000",
      "whatsapp_msgs_added": 500,
      "is_template": false,
      "is_confirmation_order": true,
      "msg_number": 100,
      "t_msg_number": 50,
      "order_msg": 500,
      "start_date": "2026-12-01",
      "end_date": "2027-01-01",
      "t_start_date": null,
      "t_end_date": null,
      "order_start_date": "2026-12-05",
      "order_end_date": "2027-01-05"
    }
  }
  ```

---

## 3. تفعيل باقة مباشرة لرقم واتساب (Activate Package for WhatsItem)
- **Endpoint**: `POST /api/admin/users/{user_id}/whats-items/{whats_item_id}/activate-package`
- **Headers**:
  - `Authorization: Bearer <admin_token>`
  - `Accept: application/json`
  - `Content-Type: application/json`
- **Params**:
  - `user_id` (path param)
  - `whats_item_id` (path param)
- **Body**:
  ```json
  {
    "package_id": 15
  }
  ```
- **Response (`200 OK`)**:
  يعيد بيانات `whats_item` المحدثة شاملة الحقول الجديدة:
  - `order_msg` (int)
  - `order_start_date` (`YYYY-MM-DD` أو `null`)
  - `order_end_date` (`YYYY-MM-DD` أو `null`)

---

## ملخص ما يحتاجه فرونت إند Meta Admin
1. إضافة `confirmation_order` في قوائم اختيار وفلترة `package.type`.
2. عرض الحقول الجديدة (`order_msg`, `order_start_date`, `order_end_date`) في شاشات تفاصيل الـ `WhatsItem` وحالة اشتراكات المستخدمين بجانب `msg_number` و `t_msg_number`.
