\# eHowMe Migrate

WordPress plugin: export/import ทั้งเว็บ (DB + wp-content) และ backup ขึ้น Google Drive



\## กติกา

\- PHP 8.1+, ต้องรันบน shared hosting (Hostinger) ได้: ห้าม shell\_exec/exec, export/import แบบ chunked AJAX กัน timeout

\- Google Drive ผ่าน OAuth 2.0 (client ID/secret ใส่ในหน้า Settings), resumable upload

\- search/replace URL ต้องรองรับ serialized data (Elementor)

\- ใช้ prefix emg\_ / EMG\_ ทุก function, class, option

\- ห้ามใช้ชื่อ โลโก้ หรือข้อความของ All-in-One WP Migration

\- ทุก AJAX ต้องเช็ค nonce + current\_user\_can('manage\_options')

\- ข้อความใน UI เขียนเป็นภาษาไทย/อังกฤษผ่าน \_\_() text domain "ehowme-migrate"

