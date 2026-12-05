# Meta User — دليل التعديلات للفرونت إند (Frontend Integration Guide)

## ملخص التعديلات
1. دعم نوع الباقة الجديد `confirmation_order` في شاشات عرض باقات واتساب والاشتراك بها.
2. إضافة حقول رصيد تأكيد الطلبات المنفصلة (`order_msg`, `order_start_date`, `order_end_date`) في بيانات `WhatsItem` دون المساس برصيد الرسائل العادي (`msg_number`) أو التمبلت (`t_msg_number`).
3. الخصم من `order_msg` يتم **فقط** بعد تأكيد ميتا إرسال رسالة تأكيد الطلب بنجاح (وليس عند الرد على التمبلت أو عند فشل الإرسال بسبب الدفع في ميتا).

---

## 1. جلب باقات واتساب والباقات العامة
- **Endpoint 1**: `GET /api/user/whats/packages`
- **Endpoint 2**: `GET /api/user/packages`
- **Headers**:
  - `Authorization: Bearer <user_token>` (مطلوب في `/api/user/whats/packages`، وغير مطلوب في `/api/user/packages`)
  - `Accept: application/json`
- **Query Params**:
  - `lang`: `ar` أو `en` (اختياري)
- **التعديل**:
  - أصبحت القوائم ترجع الباقات من نوع `confirmation_order` ضمن `whats_packages` بجانب `whats` و `all`.

---

## 2. طلب اشتراك في باقة تأكيد الطلبات (Request Subscription)
- **Endpoint**: `POST /api/user/whats/orders`
- **Headers**:
  - `Authorization: Bearer <user_token>`
  - `Accept: application/json`
  - `Content-Type: application/json`
- **Body**:
  ```json
  {
    "whats_item_id": 12,
    "package_id": 15
  }
  ```
- **Response (`201 Created`)**:
  ```json
  {
    "status": true,
    "message": "Subscription request submitted. Please complete payment.",
    "data": {
      "order_id": 104,
      "whats_item_id": 12,
      "phone": "201000000000",
      "package": {
        "id": 15,
        "name": { "ar": "باقة تأكيد الطلبات", "en": "Order Confirmation" },
        "msg_number": 500,
        "months": 1
      },
      "price": 300,
      "total_discount": 0,
      "total_tax": 0,
      "final_price": 300,
      "status": "faild",
      "whats_item": {
        "id": 12,
        "msg_number": 100,
        "t_msg_number": 50,
        "order_msg": 0,
        "order_start_date": null,
        "order_end_date": null
      },
      "payment_url": "https://accept.paymob.com/...",
      "paymob_url": "https://accept.paymob.com/..."
    }
  }
  ```
- **ملاحظة**: بعد إتمام الدفع عبر Paymob، يتم شحن `order_msg` وتحديد `order_start_date` و `order_end_date` تلقائياً حسب `package.months` دون تعديل `msg_number` أو `start_date` أو `end_date`.

---

## 3. إعدادات ربط المتجر (`TenantECommerce`) مع `WhatsItem`
في شاشة إعدادات ربط المتجر (Custom Platform) لرقم الواتساب، يضع المستخدم البيانات القادمة من `TenantECommerce`:
- **`custom_api_key`**: القيمة القادمة من `GET /api/sub_admin/settings` -> `settings.api_key`.
- **`api_confirm_url`**: `https://<tenant-domain>/api/webhooks/orders/confirm`
- **`api_reject_url`**: `https://<tenant-domain>/api/webhooks/orders/reject`
- **`api_edit_url`**: `https://<tenant-domain>/api/webhooks/orders/edit`
- **`products_link`**: `https://<tenant-domain>/api/public/products`

---

## ملخص ما يحتاجه فرونت إند Meta User
1. عرض رصيد باقة تأكيد الطلبات (`order_msg`, `order_start_date`, `order_end_date`) في لوحة المستخدم الخاصة برقم الواتساب بشكل منفصل عن رصيد المحادثات (`msg_number`) والحملات (`t_msg_number`).
2. السماح للمستخدم باختيار وشراء باقات `confirmation_order` من قائمة باقات الواتساب.
