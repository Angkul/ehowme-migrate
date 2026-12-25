<?php
/**
 * วิธีใช้ (How to use) — written in Thai for the site owner, with Cloudflare Tunnel notes.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

$emg_report   = EMG_Env::report();
$emg_redirect = EMG_GDrive::redirect_uri();
$emg_wpconfig = "// EHM WP Migrate: เว็บอยู่หลัง Cloudflare Tunnel ให้ WordPress รู้ว่าผู้ใช้เข้าด้วย HTTPS\n"
	. "if ( ( isset( \$_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === \$_SERVER['HTTP_X_FORWARDED_PROTO'] )\n"
	. "\t|| ( isset( \$_SERVER['HTTP_CF_VISITOR'] ) && false !== strpos( \$_SERVER['HTTP_CF_VISITOR'], 'https' ) ) ) {\n"
	. "\t\$_SERVER['HTTPS'] = 'on';\n"
	. "}";
$emg_nginx    = "location ^~ /wp-content/" . EMG_Storage::DIR_NAME . "/ {\n\tdeny all;\n\treturn 403;\n}";

// Facts about this server for ready-to-paste SSH commands.
$emg_root     = untrailingslashit( ABSPATH );
$emg_config   = is_file( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
$emg_php      = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$emg_web_user = 'www-data';
if ( function_exists( 'posix_geteuid' ) && function_exists( 'posix_getpwuid' ) ) {
	$emg_pw = posix_getpwuid( posix_geteuid() );
	if ( is_array( $emg_pw ) && ! empty( $emg_pw['name'] ) ) {
		$emg_web_user = (string) $emg_pw['name'];
	}
}
$emg_wp       = 'sudo -u ' . $emg_web_user . ' wp';
$emg_host     = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
$emg_ssh_cfg  = "Host home-server\n\tHostName ssh." . ( $emg_host ? $emg_host : 'example.com' ) . "\n\tUser <ชื่อผู้ใช้ในเครื่อง>\n\tProxyCommand cloudflared access ssh --hostname %h";
?>
<div class="emg-grid emg-help">
	<div class="emg-main">
		<div class="emg-card">
			<h2>วิธีใช้ EHM WP Migrate</h2>
			<p class="emg-lead">ย้ายหรือสำรองเว็บทั้งเว็บ (ฐานข้อมูล + โฟลเดอร์ wp-content) เป็นไฟล์เดียว แล้วดาวน์โหลดหรือส่งขึ้น Google Drive</p>
			<p><a href="<?php echo esc_url( EMG_DOCS_URL ); ?>" target="_blank" rel="noopener">อ่านคู่มือฉบับเต็มที่ ehowme.com</a></p>

			<h3><span class="emg-num">1</span> สำรองเว็บ (Export)</h3>
			<ol>
				<li>ไปที่เมนู <strong>EHM WP Migrate → Export</strong></li>
				<li>ถ้าไม่อยากเอาบางส่วน กด <em>Advanced options</em> แล้วติ๊กสิ่งที่จะไม่เอา (เช่น สแปมคอมเมนต์ หรือโฟลเดอร์แคช)</li>
				<li>กด <strong>Download to computer</strong> เพื่อดาวน์โหลด หรือ <strong>Upload to Google Drive</strong> เพื่อส่งขึ้น Drive</li>
				<li>รอจนแถบเต็ม 100% <strong>อย่าปิดแท็บ</strong> ระหว่างทำงาน (เว็บใหญ่อาจใช้หลายนาที)</li>
			</ol>

			<h3><span class="emg-num">2</span> ย้ายไปเว็บใหม่ / กู้คืน (Import)</h3>
			<ol>
				<li>ติดตั้ง WordPress ว่าง ๆ ที่ปลายทาง แล้วติดตั้งปลั๊กอินนี้ (Plugins → Add New → Upload Plugin → เลือก <code>ehowme-migrate.zip</code>)</li>
				<li>ไปที่ <strong>EHM WP Migrate → Import</strong> แล้วลากไฟล์ .zip (หรือ .tar) มาวาง</li>
				<li>ตรวจข้อมูลในหน้าต่างยืนยัน ติ๊ก "I understand…" แล้วกด <strong>Import now</strong></li>
				<li>เสร็จแล้วระบบจะให้ล็อกอินใหม่ ด้วย<strong>ชื่อผู้ใช้และรหัสผ่านของเว็บต้นทาง</strong></li>
				<li>ไปที่ <strong>Settings → Permalinks</strong> แล้วกด <strong>Save Changes</strong> หนึ่งครั้ง</li>
			</ol>
			<p class="emg-meta">ที่อยู่เว็บเก่าในฐานข้อมูลจะถูกเปลี่ยนเป็นที่อยู่ของเว็บนี้ให้อัตโนมัติ (รองรับข้อมูลแบบ serialized ของธีมและ page builder)</p>

			<h3><span class="emg-num">3</span> ไฟล์สำรองที่เก็บไว้ (Backups)</h3>
			<p>หน้า <strong>Backups</strong> แสดงไฟล์สำรองที่อยู่บนเครื่องนี้ กดดาวน์โหลด, ส่งขึ้น Drive, กู้คืน (Restore) หรือลบได้</p>

			<h3><span class="emg-num">4</span> เชื่อม Google Drive (ทำครั้งเดียว)</h3>
			<ol>
				<li>เปิด <code>console.cloud.google.com</code> สร้างโปรเจกต์ใหม่</li>
				<li>APIs &amp; Services → Library → เปิดใช้ <strong>Google Drive API</strong></li>
				<li>Google Auth Platform → เลือก <strong>External</strong> ใส่ชื่อแอปและอีเมล แล้วไปที่ <strong>Audience</strong> กด <strong>Publish app</strong> (ถ้าค้างเป็น Testing การเชื่อมต่อจะหลุดทุก 7 วัน)</li>
				<li>Credentials → Create credentials → <strong>OAuth client ID</strong> → ชนิด <strong>Web application</strong></li>
				<li>ช่อง <em>Authorized redirect URIs</em> ใส่ที่อยู่นี้ให้ตรงทุกตัวอักษร:
					<div class="emg-copy"><input type="text" id="emg-help-redirect" class="large-text code" readonly value="<?php echo esc_attr( $emg_redirect ); ?>"><button type="button" class="button emg-copy-btn" data-copy="#emg-help-redirect">Copy</button></div>
				</li>
				<li>คัดลอก <strong>Client ID</strong> และ <strong>Client secret</strong> ไปใส่ที่ <a href="<?php echo esc_url( admin_url( 'admin.php?page=emg-settings' ) ); ?>">Settings</a> → Save settings → กด <strong>Connect Google Drive</strong> แล้วกดอนุญาต</li>
			</ol>
		</div>

		<div class="emg-card">
			<h2>เว็บที่บ้านผ่าน Cloudflare Tunnel</h2>
			<ul class="emg-bullets">
				<li><strong>เปิดหน้าแอดมินด้วยโดเมนจริงแบบ https</strong> (เช่น <code><?php echo esc_html( (string) get_option( 'home' ) ); ?></code>) ตอนกด Connect Google Drive — อย่าเปิดด้วย IP ในบ้านหรือ localhost เพราะ Google จะส่งกลับมาที่โดเมนจริงเสมอ</li>
				<li>Google รับ redirect URI แบบ <strong>https เท่านั้น</strong> ปลั๊กอินจึงสร้างที่อยู่แบบ https ให้อัตโนมัติเมื่อเว็บใช้ https ผ่าน Cloudflare</li>
				<li>Cloudflare รับคำขอได้ไม่เกิน <strong><?php echo esc_html( size_format( EMG_Env::CLOUDFLARE_MAX_BODY ) ); ?></strong> และรอคำตอบไม่เกิน <strong><?php echo (int) EMG_Env::CLOUDFLARE_TIMEOUT_SEC; ?> วินาที</strong> — ปลั๊กอินอัปโหลดทีละไม่เกิน <?php echo esc_html( size_format( EMG_Importer::upload_chunk_size() ) ); ?> และทำงานรอบละประมาณ <?php echo (int) round( EMG_Job::step_seconds() ); ?> วินาที จึงไม่ติดข้อจำกัดนี้</li>
				<li>ถ้าใช้ <strong>Cloudflare Access</strong> ป้องกัน /wp-admin ให้ล็อกอิน Access ก่อน แล้วค่อยใช้งานตามปกติ (การเชื่อม Google ผ่านเบราว์เซอร์จึงยังใช้ได้)</li>
				<li>เครื่องที่บ้านอาจเสียหรือไฟดับได้ — แนะนำให้ <strong>ส่งไฟล์สำรองขึ้น Google Drive</strong> เก็บไว้นอกบ้านด้วย</li>
			</ul>

		</div>

		<div class="emg-card">
			<h2>ตั้งค่าเครื่องที่บ้านผ่าน SSH</h2>
			<p class="emg-lead">คำสั่งด้านล่างใช้ที่อยู่จริงของเครื่องนี้แล้ว คัดลอกไปวางในหน้าต่าง SSH ได้เลย (สำหรับ Ubuntu/Debian)</p>

			<h3><span class="emg-num">1</span> เข้าเครื่องผ่าน Cloudflare Tunnel</h3>
			<p>ถ้าเปิด SSH ผ่าน Tunnel ไว้ (เช่น <code>ssh.<?php echo esc_html( $emg_host ? $emg_host : 'example.com' ); ?></code>) ให้ติดตั้ง <code>cloudflared</code> บนคอมพิวเตอร์ที่ใช้ แล้วเพิ่มใน <code>~/.ssh/config</code>:</p>
			<pre class="emg-code"><?php echo esc_html( $emg_ssh_cfg ); ?></pre>
			<pre class="emg-code">ssh home-server
cd <?php echo esc_html( $emg_root ); ?></pre>

			<h3><span class="emg-num">2</span> ใช้ปลั๊กอินจากบรรทัดคำสั่ง (WP-CLI)</h3>
			<p>ไม่ต้องเปิดเบราว์เซอร์ค้างไว้ และไม่ติดเวลา 100 วินาทีของ Cloudflare ถ้ายังไม่มีคำสั่ง <code>wp</code> ให้ติดตั้งก่อน:</p>
			<pre class="emg-code">curl -O https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
chmod +x wp-cli.phar
sudo mv wp-cli.phar /usr/local/bin/wp</pre>
			<pre class="emg-code"><?php echo esc_html( $emg_wp ); ?> ehowme status                 # ตรวจระบบ
<?php echo esc_html( $emg_wp ); ?> ehowme export                 # สำรองเว็บเก็บไว้ในเครื่อง
<?php echo esc_html( $emg_wp ); ?> ehowme export --drive         # สำรองแล้วส่งขึ้น Google Drive
<?php echo esc_html( $emg_wp ); ?> ehowme backups                # ดูรายการไฟล์สำรอง
<?php echo esc_html( $emg_wp ); ?> ehowme drive-upload ชื่อไฟล์.zip
<?php echo esc_html( $emg_wp ); ?> ehowme import /path/to/ไฟล์.zip   # กู้คืน/ย้ายเว็บ (ถามยืนยันก่อน)</pre>
			<p class="emg-meta">ต้องเชื่อม Google Drive ในหน้า Settings ผ่านเบราว์เซอร์ครั้งแรกก่อน หลังจากนั้นคำสั่ง <code>--drive</code> ใช้ได้เลย</p>

			<h3><span class="emg-num">3</span> สำรองขึ้น Google Drive อัตโนมัติทุกคืน</h3>
			<pre class="emg-code">sudo crontab -u <?php echo esc_html( $emg_web_user ); ?> -e
# เพิ่มบรรทัดนี้ (ตี 3 ทุกวัน):
0 3 * * * cd <?php echo esc_html( $emg_root ); ?> &amp;&amp; /usr/local/bin/wp ehowme export --drive --keep=7 --quiet</pre>
			<p class="emg-meta"><code>--keep=7</code> เก็บไฟล์สำรองในเครื่องไว้แค่ 7 ไฟล์ล่าสุด ไม่ให้ดิสก์เต็ม (ไฟล์บน Google Drive ไม่ถูกลบ)</p>
			<p class="emg-meta">ถ้าไม่อยากเก็บสำเนาในเครื่องด้วย ให้เอาติ๊ก "Keep a copy on this server too" ออกในหน้า Settings</p>

			<h3><span class="emg-num">4</span> ให้ WordPress รู้ว่าเข้าด้วย HTTPS</h3>
			<p><?php echo EMG_Env::https_mismatch() ? '<strong>เครื่องนี้ต้องทำข้อนี้</strong> — ' : ''; ?>ถ้าลิงก์ในแอดมินเป็น http หรือเข้าแล้ววนรีไดเรกต์ ให้สำรองไฟล์แล้วเปิดแก้ <code>wp-config.php</code> วางโค้ดไว้ก่อนบรรทัด <code>/* That's all, stop editing! */</code></p>
			<pre class="emg-code">sudo cp <?php echo esc_html( $emg_config ); ?> <?php echo esc_html( $emg_config ); ?>.bak
sudo nano <?php echo esc_html( $emg_config ); ?></pre>
			<pre class="emg-code"><?php echo esc_html( $emg_wpconfig ); ?></pre>

			<h3><span class="emg-num">5</span> กันคนนอกโหลดไฟล์สำรอง (เฉพาะ nginx)</h3>
			<p><?php echo EMG_Env::htaccess_ignored() ? '<strong>เครื่องนี้ใช้ nginx/Caddy จึงต้องทำข้อนี้</strong> — ' : 'Apache อ่าน .htaccess ที่ปลั๊กอินสร้างให้อยู่แล้ว ข้ามข้อนี้ได้ ถ้าใช้ nginx: '; ?>เพิ่มกฎนี้ในไฟล์ตั้งค่าเว็บของ nginx (ภายในบล็อก <code>server { … }</code>) แล้วทดสอบและรีโหลด</p>
			<pre class="emg-code">sudo nano /etc/nginx/sites-available/&lt;ชื่อไฟล์เว็บ&gt;</pre>
			<pre class="emg-code"><?php echo esc_html( $emg_nginx ); ?></pre>
			<pre class="emg-code">sudo nginx -t &amp;&amp; sudo systemctl reload nginx</pre>

			<h3><span class="emg-num">6</span> ถ้า System check บอกว่าไม่มี ZipArchive</h3>
			<pre class="emg-code">sudo apt install php<?php echo esc_html( $emg_php ); ?>-zip
sudo systemctl restart php<?php echo esc_html( $emg_php ); ?>-fpm   # หรือ: sudo systemctl restart apache2</pre>

			<h3><span class="emg-num">7</span> ดึงไฟล์สำรองลงคอมพิวเตอร์ผ่าน SSH</h3>
			<pre class="emg-code">scp home-server:<?php echo esc_html( EMG_Storage::backups_dir() ); ?>/ชื่อไฟล์.zip .</pre>
		</div>
	</div>

	<aside class="emg-card emg-side">
		<h3>ตรวจระบบ (System check)</h3>
		<ul class="emg-checks">
			<?php foreach ( $emg_report as $emg_row ) : ?>
				<li class="<?php echo $emg_row['ok'] ? 'is-ok' : 'is-warn'; ?>">
					<span class="emg-check-label"><?php echo esc_html( $emg_row['label'] ); ?></span>
					<span class="emg-check-value"><?php echo esc_html( $emg_row['value'] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	</aside>
</div>
