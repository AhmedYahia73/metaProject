# توثيق التعديلات والـ APIs الخاصة بالمبيعات (Sales) وبيانات المالك في إدارة المستخدمين

هذا المستند يشرح جميع التعديلات التي تمت على قاعدة البيانات، النماذج (Models)، وحدة التحكم (`App\Http\Controllers\api\admin\UserController`)، وواجهات برمجة التطبيقات (APIs) المخصصة لفريق الـ Frontend.

---

## 1. ملخص التعديلات (Overview of Changes)

1. **إنشاء جدول ونموذج `Sale` (`sales`):**
   - الجدول `sales` يحتوي على:
     - `id`: المعرف الأساسي (`BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY`).
     - `name`: اسم مسؤول المبيعات (`VARCHAR(255) NOT NULL`).
     - `status`: حالة التفعيل (`TINYINT(1) NOT NULL DEFAULT 1` / `boolean` بقيمة افتراضية `true`).
     - `created_at`, `updated_at`: الطوابع الزمنية (`TIMESTAMP NULL`).
   - النموذج: `App\Models\Sale` مع علاقة `users()` (`hasMany(User::class, 'sales_id')`) وتحويل `status` إلى `boolean`.

2. **إضافة حقول المبيعات والمالك لجدول ونموذج `User` (`users`):**
   - `sales_id`: مفتاح أجنبي (`BIGINT UNSIGNED NULL`) مرتبط بجدول `sales(id)` مع `ON DELETE SET NULL`.
   - `owner_name`: اسم المالك (`VARCHAR(255) NULL`).
   - `owner_phone`: رقم هاتف المالك (`VARCHAR(255) NULL`).
   - في نموذج `App\Models\User`: إضافة الحقول الثلاثة إلى `$fillable` وإضافة علاقة `sale()` (`belongsTo(Sale::class, 'sales_id')`).

3. **تحديث `App\Http\Controllers\api\admin\UserController`:**
   - إضافة دالة `salesList()` لعرض مسؤولي المبيعات المفعلين فقط (`status = true`) بالحقول `id` و `name` فقط لاستخدامها في قوائم الاختيار (Dropdown/Select).
   - تحديث `index` لعرض علاقة `sale` والحقول الجديدة، ودعم الفلترة عبر `sales_id` والبحث في `owner_name` و `owner_phone`.
   - تحديث `store` و `update` لقبول وحفظ والتحقق من `sales_id` و `owner_name` و `owner_phone`.
   - تحديث `show` لتحميل علاقة `sale` وإرجاعها مع بيانات المستخدم.

4. **المسارات (`routes/api.php`):**
   - إضافة المسار `GET /api/admin/users/sales` داخل مجموعة `auth:sanctum` و `admin` قبل `Route::apiResource('users', UserController::class)`.

---

## 2. استعلامات SQL لتعديلات قاعدة البيانات (MySQL)

### تطبيق التعديلات (Up)

```sql
-- 1. إنشاء جدول sales
CREATE TABLE `sales` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(255) NOT NULL,
    `status` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. إضافة الحقول الجديدة والعلاقة لجدول users
ALTER TABLE `users`
    ADD COLUMN `sales_id` BIGINT UNSIGNED NULL AFTER `role`,
    ADD COLUMN `owner_name` VARCHAR(255) NULL AFTER `sales_id`,
    ADD COLUMN `owner_phone` VARCHAR(255) NULL AFTER `owner_name`,
    ADD CONSTRAINT `users_sales_id_foreign`
        FOREIGN KEY (`sales_id`) REFERENCES `sales` (`id`)
        ON DELETE SET NULL;
```

### التراجع عن التعديلات (Rollback / Down)

```sql
ALTER TABLE `users`
    DROP FOREIGN KEY `users_sales_id_foreign`,
    DROP COLUMN `sales_id`,
    DROP COLUMN `owner_name`,
    DROP COLUMN `owner_phone`;

DROP TABLE IF EXISTS `sales`;
```

---

## 3. الترويسات المشتركة (Common Headers)

جميع الـ Endpoints التالية تتبع مجموعة الإدارة وتتطلب مصادقة Admin (`role: admin`):

```http
Authorization: Bearer {admin_token}
Accept: application/json
Content-Type: application/json
```

---

## 4. واجهات برمجة التطبيقات (API Endpoints)

### 4.1 عرض قائمة المبيعات للاختيار (Get Active Sales List for Selection)

يعيد قائمة مسؤولي المبيعات المفعلين فقط (`status = true`) مع `id` و `name` فقط لاستخدامها في القوائم المنسدلة داخل نماذج إنشاء وتعديل المستخدم.

* **Method & Endpoint:** `GET /api/admin/users/sales`
* **Headers:**
  ```http
  Authorization: Bearer {admin_token}
  Accept: application/json
  ```
* **Query Params:** لا يوجد.
* **Body:** لا يوجد.

* **Success Response (`200 OK`):**
  ```json
  {
    "status": true,
    "data": [
      {
        "id": 2,
        "name": "Sara Sales"
      },
      {
        "id": 1,
        "name": "Ahmed Sales"
      }
    ]
  }
  ```

* **Error Responses:**
  * `401 Unauthorized`: في حال عدم إرسال التوكن أو انتهاء صلاحيته.
    ```json
    {
      "message": "Unauthenticated."
    }
    ```
  * `403 Forbidden`: في حال كان المستخدم لا يملك صلاحية `admin`.

---

### 4.2 عرض قائمة المستخدمين (List Users)

* **Method & Endpoint:** `GET /api/admin/users`
* **Headers:**
  ```http
  Authorization: Bearer {admin_token}
  Accept: application/json
  ```
* **Query Params:**
  | المعامل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `page` | `integer` | لا | رقم الصفحة (الافتراضي: `1`) |
  | `per_page` | `integer` | لا | عدد العناصر في الصفحة من `1` إلى `100` (الافتراضي: `15`) |
  | `phone_status` | `string` | لا | فلترة حسب حالة رقم الواتساب (`pending_otp`, `verified`, `active`) |
  | `sales_id` | `integer` | لا | **[جديد]** فلترة المستخدمين حسب معرف مسؤول المبيعات (`sales.id`) |
  | `search` | `string` | لا | **[محدث]** بحث في: `restuarant_name`, `phone`, `name`, `email`, `owner_name`, `owner_phone` |
  | `paginate` | `boolean` | لا | تفعيل أو إلغاء الـ Pagination (الافتراضي: `true`) |
  | `from` | `date` | لا | تاريخ بداية احتساب التوكنز اليومية |
  | `to` | `date` | لا | تاريخ نهاية احتساب التوكنز اليومية |

* **Success Response (`200 OK`):**
  ```json
  {
    "status": true,
    "data": {
      "current_page": 1,
      "data": [
        {
          "id": 15,
          "name": "Al-Nile",
          "email": "nile@example.com",
          "phone": "01012345678",
          "restuarant_name": "Al-Nile Grill",
          "role": "user",
          "sales_id": 1,
          "owner_name": "Mahmoud Hassan",
          "owner_phone": "01122334455",
          "is_active": true,
          "total_tokens": 0,
          "created_at": "2026-11-29T12:30:00.000000Z",
          "updated_at": "2026-11-29T12:30:00.000000Z",
          "sale": {
            "id": 1,
            "name": "Ahmed Sales"
          },
          "whats_items": []
        }
      ],
      "first_page_url": "http://localhost/api/admin/users?page=1",
      "last_page": 1,
      "per_page": 15,
      "total": 1
    },
    "pagination": {
      "current_page": 1,
      "last_page": 1,
      "per_page": 15,
      "total": 1,
      "from": 1,
      "to": 1,
      "has_more": false
    }
  }
  ```

---

### 4.3 إنشاء مستخدم جديد (Create User)

* **Method & Endpoint:** `POST /api/admin/users`
* **Headers:**
  ```http
  Authorization: Bearer {admin_token}
  Accept: application/json
  Content-Type: application/json
  ```
* **Request Body:**
  | الحقل | النوع | إجباري؟ | القواعد (Validation) | الوصف |
  |---|---|---|---|---|
  | `phone` | `string` | نعم | `required\|string\|max:50\|unique:users,phone` | رقم هاتف الحساب / المطعم |
  | `password` | `string` | نعم | `required\|string\|min:6` | كلمة المرور |
  | `restuarant_name` | `string` | نعم | `required\|string\|max:255` | اسم المطعم أو المتجر |
  | `name` | `string\|null` | لا | `sometimes\|nullable\|string\|max:255` | اسم المستخدم (إن لم يُرسل يُأخذ من `restuarant_name`) |
  | `email` | `string\|null` | لا | `sometimes\|nullable\|email\|max:255\|unique:users,email` | البريد الإلكتروني |
  | `sales_id` | `integer\|null` | لا | `sometimes\|nullable\|integer\|exists:sales,id` | **[جديد]** معرف مسؤول المبيعات |
  | `owner_name` | `string\|null` | لا | `sometimes\|nullable\|string\|max:255` | **[جديد]** اسم المالك |
  | `owner_phone` | `string\|null` | لا | `sometimes\|nullable\|string\|max:50` | **[جديد]** رقم هاتف المالك |
  | `auto_request_code` | `boolean` | لا | `sometimes\|boolean` | طلب كود تفعيل Meta تلقائياً (الافتراضي `true`) |
  | `code_method` | `string` | لا | `sometimes\|in:SMS,VOICE` | طريقة إرسال كود Meta (الافتراضي `SMS`) |

* **Example Request Body:**
  ```json
  {
    "phone": "01012345678",
    "password": "password123",
    "restuarant_name": "Al-Nile Grill",
    "name": "Al-Nile",
    "email": "nile@example.com",
    "sales_id": 1,
    "owner_name": "Mahmoud Hassan",
    "owner_phone": "01122334455",
    "auto_request_code": false
  }
  ```

* **Success Response (`201 Created`):**
  ```json
  {
    "status": true,
    "message": "User created successfully.",
    "data": {
      "id": 15,
      "phone": "01012345678",
      "restuarant_name": "Al-Nile Grill",
      "name": "Al-Nile",
      "email": "nile@example.com",
      "sales_id": 1,
      "owner_name": "Mahmoud Hassan",
      "owner_phone": "01122334455",
      "role": "user",
      "created_at": "2026-11-29T12:30:00.000000Z",
      "updated_at": "2026-11-29T12:30:00.000000Z",
      "whats_items": [
        {
          "id": 20,
          "user_id": 15,
          "phone": "01012345678",
          "phone_status": "pending_otp"
        }
      ],
      "sale": {
        "id": 1,
        "name": "Ahmed Sales"
      }
    },
    "whats_item": {
      "id": 20,
      "user_id": 15,
      "phone": "01012345678",
      "phone_status": "pending_otp"
    },
    "meta": {
      "meta_registered": false,
      "notice": "Meta credentials (META_WABA_ID, META_SYSTEM_USER_TOKEN) are not configured in .env."
    }
  }
  ```

* **Validation Error (`422 Unprocessable Entity`):**
  ```json
  {
    "message": "The selected sales id is invalid.",
    "errors": {
      "sales_id": [
        "The selected sales id is invalid."
      ]
    }
  }
  ```

---

### 4.4 عرض تفاصيل مستخدم محدد (Show User)

* **Method & Endpoint:** `GET /api/admin/users/{user}`
* **Headers:**
  ```http
  Authorization: Bearer {admin_token}
  Accept: application/json
  ```
* **Path Params:**
  | المعامل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `user` | `integer` | نعم | معرف المستخدم (`users.id`) |

* **Success Response (`200 OK`):**
  ```json
  {
    "status": true,
    "data": {
      "id": 15,
      "name": "Al-Nile",
      "email": "nile@example.com",
      "phone": "01012345678",
      "restuarant_name": "Al-Nile Grill",
      "role": "user",
      "sales_id": 1,
      "owner_name": "Mahmoud Hassan",
      "owner_phone": "01122334455",
      "created_at": "2026-11-29T12:30:00.000000Z",
      "updated_at": "2026-11-29T12:30:00.000000Z",
      "whats_items": [],
      "messenger_accounts": [],
      "sale": {
        "id": 1,
        "name": "Ahmed Sales"
      }
    }
  }
  ```

* **Error Response (`404 Not Found`):**
  ```json
  {
    "status": false,
    "message": "User not found."
  }
  ```

---

### 4.5 تعديل بيانات مستخدم (Update User)

* **Method & Endpoint:** `PUT /api/admin/users/{user}` أو `PATCH /api/admin/users/{user}`
* **Headers:**
  ```http
  Authorization: Bearer {admin_token}
  Accept: application/json
  Content-Type: application/json
  ```
* **Path Params:**
  | المعامل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `user` | `integer` | نعم | معرف المستخدم (`users.id`) |

* **Request Body:** (جميع الحقول اختيارية، أرسل فقط الحقول المراد تعديلها؛ يمكن إرسال `null` لمسح القيم القابلة للإلغاء)
  | الحقل | النوع | القواعد (Validation) | الوصف |
  |---|---|---|---|
  | `phone` | `string` | `sometimes\|required\|string\|max:50\|unique:users,phone,{id}` | رقم الهاتف |
  | `password` | `string\|null` | `sometimes\|nullable\|string\|min:6` | كلمة المرور الجديدة |
  | `restuarant_name` | `string` | `sometimes\|required\|string\|max:255` | اسم المطعم |
  | `name` | `string\|null` | `sometimes\|nullable\|string\|max:255` | اسم المستخدم |
  | `email` | `string\|null` | `sometimes\|nullable\|email\|max:255\|unique:users,email,{id}` | البريد الإلكتروني |
  | `sales_id` | `integer\|null` | `sometimes\|nullable\|integer\|exists:sales,id` | **[جديد]** معرف مسؤول المبيعات |
  | `owner_name` | `string\|null` | `sometimes\|nullable\|string\|max:255` | **[جديد]** اسم المالك |
  | `owner_phone` | `string\|null` | `sometimes\|nullable\|string\|max:50` | **[جديد]** رقم هاتف المالك |
  | `phone_status` | `string` | `sometimes\|in:pending_otp,verified,active` | حالة رقم الواتساب الأساسي |

* **Example Request Body:**
  ```json
  {
    "sales_id": 2,
    "owner_name": "Mahmoud Hassan Updated",
    "owner_phone": "01199887766"
  }
  ```

* **Success Response (`200 OK`):**
  ```json
  {
    "status": true,
    "message": "User updated successfully.",
    "data": {
      "id": 15,
      "name": "Al-Nile",
      "email": "nile@example.com",
      "phone": "01012345678",
      "restuarant_name": "Al-Nile Grill",
      "role": "user",
      "sales_id": 2,
      "owner_name": "Mahmoud Hassan Updated",
      "owner_phone": "01199887766",
      "whats_items": [],
      "sale": {
        "id": 2,
        "name": "Sara Sales"
      }
    }
  }
  ```

---

### 4.6 حذف مستخدم (Delete User)

* **Method & Endpoint:** `DELETE /api/admin/users/{user}`
* **Headers:**
  ```http
  Authorization: Bearer {admin_token}
  Accept: application/json
  ```
* **Success Response (`200 OK`):**
  ```json
  {
    "status": true,
    "message": "User deleted successfully."
  }
  ```


---

# القسم الثاني: تتبع حملات الرسائل الجماعية والفشل اللحظي (Bulk Messages Tracking & Real-Time)

## 5. شرح التعديلات البرمجية (Backend Changes)

1. **إنشاء جدول ونموذج الحملات `BroadcastCampaign` (`broadcast_campaigns`):**
   - يخزن الحملة المرتبطة بالمستخدم (`user_id`) ورقم الواتساب (`whats_item_id`) ونص الرسالة (`message`) وعدد العملاء (`total_clients`) وحالة الحملة (`queued`, `processing`, `completed`).
2. **إنشاء جدول ونموذج المستلمين `BroadcastCampaignRecipient` (`broadcast_campaign_recipients`):**
   - يخزن حالة كل عميل داخل الحملة: `pending`, `sent`, `delivered`, `read`, `failed`.
   - في حالة الفشل يسجل مرحلة الفشل (`failure_stage`: `pre_send`, `quota_depleted`, `api_sync`, `meta_webhook`) وكود الخطأ (`error_code`) وسببه (`error_message`) ووقت الفشل (`failed_at`).
3. **تحديث جدول ونموذج `Client` (`clients`):**
   - إضافة `has_valid_whatsapp` (افتراضياً `true`) و `whatsapp_invalid_reason`.
   - عند عودة الخطأ `131026` من Meta Webhook (الرقم غير مسجل على واتساب)، يتم تحديث `has_valid_whatsapp = false` تلقائياً، وعند تعديل رقم العميل في `PUT /api/user/clients/{client}` تعود القيمة إلى `true`.
4. **خدمة التتبع الموحدة `App\Services\BroadcastCampaignTracker`:**
   - إنشاء الحملة وتسجيل المستلمين وإطلاق `SendClientBulkMessagesJob`.
   - تحديث حالات النجاح والفشل وحساب الملخص وبث الحدث اللحظي عبر Reverb.
5. **تحديث `SendClientBulkMessagesJob` و `SendClientMessageChunkJob`:**
   - ربط كل دفعة بـ `campaign_id`.
   - التقاط عدم وجود رقم (`MISSING_PHONE`)، نفاذ الرصيد (`QUOTA_DEPLETED` وتحديث باقي العملاء المعلقين بالحملة)، وأخطاء Meta API الفورية (`api_sync`).
   - تخزين `campaign_id` و `campaign_recipient_id` مع `broadcast_wamid_{wamid}` في الـ Cache.
6. **تحديث Meta Webhook في `App\Http\Controllers\api\HomeController`:**
   - المرور على **جميع** عناصر `statuses` في الـ Webhook (بدلاً من `statuses.0` فقط).
   - تحديث حالة المستلم عند وصول `sent`, `delivered`, `read`, أو `failed`، مع استرداد رصيد `t_msg_number` وحذف `MsgSend` عند الفشل كما هو معمول به، ثم بث التحديث لحظياً للفرونت.
7. **البث اللحظي `App\Events\CampaignStatusUpdated` وقناة `routes/channels.php`:**
   - بث فوري (`ShouldBroadcastNow`) عبر **Laravel Reverb** على القناة الخاصة `user.{userId}.campaigns` باسم الحدث `campaign.status.updated`.
8. **وحدة التحكم الجديدة `App\Http\Controllers\api\user\CampaignController`:**
   - `GET /api/user/campaigns` — عرض الحملات مع عدادات الحالة.
   - `GET /api/user/campaigns/{campaign}` — عرض تفاصيل الحملة والملخص وقائمة المستلمين (مع فلترة `?status=failed` لجلب الأرقام التي لم تصلها الرسالة فقط).
   - `POST /api/user/campaigns/{campaign}/retry-failed` — إعادة إرسال الرسالة للفاشلين المؤهلين فقط.

---

## 6. استعلامات SQL لتعديلات تتبع الحملات (MySQL)

### تطبيق التعديلات (Up)

```sql
-- 1. جدول حملات الرسائل الجماعية
CREATE TABLE `broadcast_campaigns` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `whats_item_id` BIGINT UNSIGNED NOT NULL,
    `message` TEXT NOT NULL,
    `total_clients` INT UNSIGNED NOT NULL DEFAULT 0,
    `status` VARCHAR(30) NOT NULL DEFAULT 'queued',
    `started_at` TIMESTAMP NULL DEFAULT NULL,
    `completed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    INDEX `broadcast_campaigns_status_index` (`status`),
    INDEX `broadcast_campaigns_user_id_created_at_index` (`user_id`, `created_at`),
    CONSTRAINT `broadcast_campaigns_user_id_foreign`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `broadcast_campaigns_whats_item_id_foreign`
        FOREIGN KEY (`whats_item_id`) REFERENCES `whats_items` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. جدول مستلمي كل حملة وحالتهم وسبب الفشل
CREATE TABLE `broadcast_campaign_recipients` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `client_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `client_name` VARCHAR(255) NULL DEFAULT NULL,
    `whats_number` VARCHAR(50) NULL DEFAULT NULL,
    `wamid` VARCHAR(255) NULL DEFAULT NULL,
    `status` VARCHAR(30) NOT NULL DEFAULT 'pending',
    `failure_stage` VARCHAR(30) NULL DEFAULT NULL,
    `error_code` VARCHAR(50) NULL DEFAULT NULL,
    `error_message` TEXT NULL DEFAULT NULL,
    `sent_at` TIMESTAMP NULL DEFAULT NULL,
    `delivered_at` TIMESTAMP NULL DEFAULT NULL,
    `read_at` TIMESTAMP NULL DEFAULT NULL,
    `failed_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    INDEX `broadcast_campaign_recipients_wamid_index` (`wamid`),
    INDEX `broadcast_campaign_recipients_campaign_id_status_index` (`campaign_id`, `status`),
    CONSTRAINT `broadcast_campaign_recipients_campaign_id_foreign`
        FOREIGN KEY (`campaign_id`) REFERENCES `broadcast_campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `broadcast_campaign_recipients_client_id_foreign`
        FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. إضافة حالة صلاحية رقم الواتساب في جدول clients
ALTER TABLE `clients`
    ADD COLUMN `has_valid_whatsapp` TINYINT(1) NOT NULL DEFAULT 1 AFTER `whats_number`,
    ADD COLUMN `whatsapp_invalid_reason` VARCHAR(255) NULL AFTER `has_valid_whatsapp`;
```

### التراجع عن التعديلات (Rollback / Down)

```sql
ALTER TABLE `clients`
    DROP COLUMN `has_valid_whatsapp`,
    DROP COLUMN `whatsapp_invalid_reason`;

DROP TABLE IF EXISTS `broadcast_campaign_recipients`;
DROP TABLE IF EXISTS `broadcast_campaigns`;
```

---

## 7. واجهات برمجة التطبيقات الخاصة بالحملات (User Campaign APIs)

جميع هذه المسارات تتطلب توكن مستخدم (`role: user`):

```http
Authorization: Bearer {user_token}
Accept: application/json
Content-Type: application/json
```

### 7.1 إرسال رسائل جماعية للعملاء (Send Bulk Messages — المحدث)

* **Method & Endpoint:** `POST /api/user/clients/send-messages`
* **Request Body:**
  | الحقل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `whats_item_id` | `integer` | نعم | معرف رقم الواتساب المرسِل (`whats_items.id`) |
  | `client_ids` | `integer[]` | نعم | مصفوفة معرفات العملاء (`clients.id`) |
  | `msg` | `string` | نعم | نص رسالة القالب |

* **Success Response (`202 Accepted`):**
  ```json
  {
    "status": true,
    "message": "Bulk message queued successfully for 3 client(s) across 1 batch(es).",
    "data": {
      "campaign_id": 12,
      "total_clients": 3,
      "batches_count": 1,
      "whats_item_id": 5,
      "available_t_msg_number": 50,
      "realtime": {
        "channel": "user.7.campaigns",
        "event": "campaign.status.updated"
      }
    }
  }
  ```

---

### 7.2 عرض سجل الحملات (List Campaigns)

* **Method & Endpoint:** `GET /api/user/campaigns`
* **Query Params:**
  | المعامل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `page` | `integer` | لا | رقم الصفحة |
  | `per_page` | `integer` | لا | عدد العناصر في الصفحة (`1` - `100`، الافتراضي `15`) |
  | `status` | `string` | لا | فلترة بحالة الحملة: `queued`, `processing`, `completed` |
  | `whats_item_id` | `integer` | لا | فلترة برقم الواتساب المرسِل |

* **Success Response (`200 OK`):**
  ```json
  {
    "status": true,
    "data": {
      "current_page": 1,
      "data": [
        {
          "id": 12,
          "user_id": 7,
          "whats_item_id": 5,
          "message": "خصم 50% اليوم فقط!",
          "total_clients": 3,
          "status": "completed",
          "started_at": "2026-11-29T12:40:00.000000Z",
          "completed_at": "2026-11-29T12:40:12.000000Z",
          "created_at": "2026-11-29T12:39:58.000000Z",
          "pending_count": 0,
          "sent_count": 0,
          "delivered_count": 2,
          "read_count": 0,
          "failed_count": 1,
          "whats_item": {
            "id": 5,
            "phone": "+201043961914"
          }
        }
      ],
      "per_page": 15,
      "total": 1
    }
  }
  ```

---

### 7.3 عرض تفاصيل الحملة والأرقام الفاشلة (Show Campaign & Failed Numbers)

* **Method & Endpoint:** `GET /api/user/campaigns/{campaign}`
* **Path Params:**
  | المعامل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `campaign` | `integer` | نعم | معرف الحملة (`broadcast_campaigns.id`) |
* **Query Params:**
  | المعامل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `status` | `string` | لا | لجلب الفاشلين فقط مرر `failed` (القيم: `pending`, `sent`, `delivered`, `read`, `failed`) |
  | `search` | `string` | لا | بحث باسم العميل أو رقم الواتساب أو رسالة الخطأ |
  | `per_page` | `integer` | لا | عدد العناصر (`1` - `200`، الافتراضي `50`) |
  | `paginate` | `boolean` | لا | الافتراضي `true`؛ مرر `false` لجلب كل الأرقام دفعة واحدة (مفيد للتصدير) |

* **مثال لجلب الأرقام التي لم تصلها الرسالة فقط:**
  `GET /api/user/campaigns/12?status=failed`

* **Success Response (`200 OK`):**
  ```json
  {
    "status": true,
    "data": {
      "campaign": {
        "id": 12,
        "user_id": 7,
        "whats_item_id": 5,
        "message": "خصم 50% اليوم فقط!",
        "total_clients": 3,
        "status": "completed",
        "whats_item": {
          "id": 5,
          "phone": "+201043961914"
        }
      },
      "summary": {
        "total": 3,
        "pending": 0,
        "sent": 0,
        "delivered": 2,
        "read": 0,
        "failed": 1
      },
      "recipients": {
        "current_page": 1,
        "data": [
          {
            "id": 44,
            "campaign_id": 12,
            "client_id": 91,
            "client_name": "أحمد علي",
            "whats_number": "201099999999",
            "wamid": "wamid.HBgLMjAx...",
            "status": "failed",
            "failure_stage": "meta_webhook",
            "error_code": "131026",
            "error_message": "Recipient is not a valid WhatsApp user.",
            "failed_at": "2026-11-29T12:40:10.000000Z",
            "client": {
              "id": 91,
              "name": "أحمد علي",
              "whats_number": "201099999999",
              "has_valid_whatsapp": false
            }
          }
        ],
        "per_page": 50,
        "total": 1
      },
      "realtime": {
        "channel": "user.7.campaigns",
        "event": "campaign.status.updated"
      }
    }
  }
  ```

---

### 7.4 إعادة الإرسال للأرقام الفاشلة فقط (Retry Failed Recipients)

* **Method & Endpoint:** `POST /api/user/campaigns/{campaign}/retry-failed`
* **Path Params:** `campaign` (`integer`, إجباري)
* **Request Body (اختياري):**
  | الحقل | النوع | إجباري؟ | الوصف |
  |---|---|---|---|
  | `include_invalid` | `boolean` | لا | الافتراضي `false` (يستبعد الأرقام التي ثبت عدم وجود واتساب عليها `has_valid_whatsapp = false`) |

* **Success Response (`202 Accepted`):**
  ```json
  {
    "status": true,
    "message": "Retry campaign queued for 4 failed client(s) across 1 batch(es).",
    "data": {
      "campaign_id": 13,
      "total_clients": 4,
      "batches_count": 1,
      "whats_item_id": 5,
      "available_t_msg_number": 49,
      "realtime": {
        "channel": "user.7.campaigns",
        "event": "campaign.status.updated"
      }
    }
  }
  ```
* **Error Response (`422 Unprocessable Entity`):**
  ```json
  {
    "status": false,
    "message": "No eligible failed clients found to retry."
  }
  ```

---

## 8. دليل التنفيذ في الـ Frontend والـ Real-Time (Laravel Reverb + Echo)

### 8.1 إعداد الاتصال (WebSocket / Reverb Configuration)

المشروع يستخدم **Laravel Reverb** مع **Sanctum Bearer Token**:

- **Authentication Endpoint:** `POST /api/broadcasting/auth` (مسجل في `routes/api.php` بـ `auth:sanctum`).
- **Private Channel Name:** `user.{userId}.campaigns`
  *(ملاحظة: في Laravel Echo نمرر `user.{userId}.campaigns` لدالة `echo.private(...)`، ويضيف Echo البادئة `private-` تلقائياً).*
- **Event Name:** `.campaign.status.updated`
  *(يجب وضع النقطة `.` في البداية عند الاستماع في Echo لأن الباك إند يستخدم `broadcastAs()`).*

#### مثال إعداد Laravel Echo (React / TypeScript / JS):

```js
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

export const createEchoClient = (userToken, apiBaseUrl, reverbConfig) => {
  return new Echo({
    broadcaster: 'reverb',
    key: reverbConfig.appKey, // REVERB_APP_KEY
    wsHost: reverbConfig.host, // REVERB_HOST (e.g. bcknd.smartego.org)
    wsPort: reverbConfig.port ?? 443,
    wssPort: reverbConfig.port ?? 443,
    forceTLS: (reverbConfig.scheme ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
    authEndpoint: `${apiBaseUrl}/api/broadcasting/auth`,
    auth: {
      headers: {
        Authorization: `Bearer ${userToken}`,
        Accept: 'application/json',
      },
    },
  });
};
```

---

### 8.2 البيانات الواصلة في الحدث اللحظي (Event Payload)

عند حدوث أي تقدم أو فشل (سواء من الـ Background Job أو من Meta Webhook)، يستقبل الفرونت هذا الكائن على الحدث `.campaign.status.updated`:

```json
{
  "campaign_id": 12,
  "status": "processing",
  "summary": {
    "total": 100,
    "pending": 60,
    "sent": 25,
    "delivered": 12,
    "read": 0,
    "failed": 3
  },
  "latest_failure": {
    "recipient_id": 44,
    "client_id": 91,
    "client_name": "أحمد علي",
    "whats_number": "201099999999",
    "failure_stage": "meta_webhook",
    "error_code": "131026",
    "error_message": "Recipient is not a valid WhatsApp user.",
    "failed_at": "2026-11-29T12:40:10+00:00"
  },
  "updated_at": "2026-11-29T12:40:10+00:00"
}
```

> **ملاحظة:** عندما يكون الحدث ناتجاً عن تحديث نجاح (`delivered` / `read`) أو اكتمال دفعة بدون فشل جديد، تكون قيمة `latest_failure` هي `null`.

---

### 8.3 خطوات العمل في واجهة المستخدم (Frontend Implementation Flow)

1. **الاشتراك مرة واحدة عند فتح لوحة المستخدم (أو صفحة العملاء/الحملات):**
   ```js
   const channel = echo.private(`user.${currentUser.id}.campaigns`);

   channel.listen('.campaign.status.updated', (payload) => {
     // 1. تحديث عدادات الحملة وشريط التقدم (Progress Bar) لـ payload.campaign_id
     updateCampaignSummary(payload.campaign_id, payload.status, payload.summary);

     // 2. إذا كان هناك فشل جديد، أضفه فوراً لقائمة الأرقام الفاشلة في الواجهة بدون إعادة تحميل
     if (payload.latest_failure) {
       prependFailedRecipient(payload.campaign_id, payload.latest_failure);
     }
   });
   ```

2. **عند ضغط المستخدم على "إرسال للعملاء" (`POST /api/user/clients/send-messages`):**
   - احفظ `data.campaign_id` من الاستجابة (`202 Accepted`).
   - اعرض للمستخدم بطاقة متابعة الحملة (Progress Bar: `(total - pending) / total * 100%`) باستخدام `summary` القادمة لحظياً من Reverb.

3. **عند عمل Refresh للصفحة أو فتح سجل الحملات لاحقاً (Offline / Reload Fallback):**
   - استدعِ `GET /api/user/campaigns/{campaign_id}?status=failed` لتحميل كل الأرقام التي لم تصلها الرسالة من قاعدة البيانات + الملخص الحالي (`summary`)، ثم استكمل الاستماع عبر Reverb لأي دفعات متأخرة (الدفعات التي تعمل بعد 5 أو 10 دقائق) أو إشعارات Meta Webhook المتأخرة.

4. **عرض جدول "الأرقام التي لم تصلها الرسالة" + الإجراءات الذكية:**
   - اعرض الأعمدة: `client_name`، `whats_number`، `error_message`، `error_code`، و `failure_stage`.
   - معاني قيم `failure_stage` لتعرضها للمستخدم بشكل واضح:
     - `pre_send`: العميل لا يملك رقم واتساب مسجل.
     - `quota_depleted`: رصيد رسائل القوالب انتهى قبل إرسال هذه الرسالة.
     - `api_sync`: رفض فوري من Meta API (مثل Rate Limit أو تنسيق رقم خاطئ).
     - `meta_webhook`: تم قبول الرسالة مبدئياً لكن Meta أبلغت بفشل التسليم (مثل `131026`: الرقم غير مسجل على واتساب).
   - إذا كان `error_code === "131026"` (أو `client.has_valid_whatsapp === false`)، اعرض شارة تحذير **"رقم غير مسجل على واتساب"** مع زر لتعديل رقم العميل.
   - أضف زر **"إعادة إرسال للفاشلين"** يستدعي `POST /api/user/campaigns/{campaign_id}/retry-failed` ويبدأ تتبع `campaign_id` الجديد بنفس الآلية.
   - أضف زر **"تصدير الأرقام الفاشلة"** عبر `GET /api/user/campaigns/{campaign_id}?status=failed&paginate=false` لتحويلها إلى CSV/Excel.

5. **تنظيف الاتصال (Cleanup):**
   - عند تسجيل الخروج أو إغلاق المكون الجذري، استدعِ:
     ```js
     echo.leave(`user.${currentUser.id}.campaigns`);
     ```
