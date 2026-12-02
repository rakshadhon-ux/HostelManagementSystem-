<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Asia/Kolkata');

try {
    $pdo = new PDO(
        "mysql:host=127.0.0.1;port=3306;charset=utf8mb4",
        "root", "",
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec("CREATE DATABASE IF NOT EXISTS hostel_management_app CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE hostel_management_app");

    $tables = [
        "CREATE TABLE IF NOT EXISTS students (
            id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL,
            email VARCHAR(160) NOT NULL, phone VARCHAR(40) NOT NULL, course VARCHAR(120) NOT NULL,
            qr_token VARCHAR(64) NULL UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS rooms (
            id INT AUTO_INCREMENT PRIMARY KEY, room_number VARCHAR(40) NOT NULL UNIQUE,
            room_type VARCHAR(80) NOT NULL, capacity INT NOT NULL, fee DECIMAL(10,2) NOT NULL DEFAULT 0
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS allocations (
            id INT AUTO_INCREMENT PRIMARY KEY, student_id INT NOT NULL, room_id INT NOT NULL,
            allocation_date DATE NOT NULL,
            FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
            FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS payments (
            id INT AUTO_INCREMENT PRIMARY KEY, student_id INT NOT NULL, amount DECIMAL(10,2) NOT NULL,
            payment_date DATE NOT NULL, payment_method VARCHAR(40) NOT NULL DEFAULT 'Cash',
            receipt_no VARCHAR(40) NULL UNIQUE,
            FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS attendance (
            id INT AUTO_INCREMENT PRIMARY KEY, student_id INT NOT NULL,
            attendance_type ENUM('CHECK-IN','CHECK-OUT') NOT NULL, scanned_at DATETIME NOT NULL,
            scanned_by VARCHAR(100) NOT NULL DEFAULT 'Hostel Gate',
            FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS complaints (
            id INT AUTO_INCREMENT PRIMARY KEY, student_id INT NOT NULL,
            subject VARCHAR(180) NOT NULL, message TEXT NOT NULL,
            status ENUM('Pending','In Progress','Resolved') NOT NULL DEFAULT 'Pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS announcements (
            id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(180) NOT NULL,
            message TEXT NOT NULL, posted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB"
    ];
    foreach ($tables as $sql) $pdo->exec($sql);

    // Upgrade older installations created by the original index.php.
    $studentCols = $pdo->query("SHOW COLUMNS FROM students")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('qr_token', $studentCols, true)) $pdo->exec("ALTER TABLE students ADD qr_token VARCHAR(64) NULL UNIQUE");
    $paymentCols = $pdo->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('receipt_no', $paymentCols, true)) $pdo->exec("ALTER TABLE payments ADD receipt_no VARCHAR(40) NULL UNIQUE");
    $pdo->exec("UPDATE students SET qr_token=REPLACE(UUID(),'-','') WHERE qr_token IS NULL OR qr_token=''");
    $pdo->exec("UPDATE payments SET receipt_no=CONCAT('HMS-',LPAD(id,6,'0')) WHERE receipt_no IS NULL OR receipt_no=''");
} catch (Throwable $e) {
    die("<h2>Database connection error</h2><p>Start Apache and MySQL in XAMPP. This project uses MySQL port 3306; change it in index.php if yours is 3306.</p><pre>" . htmlspecialchars($e->getMessage()) . "</pre>");
}

function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function go($p) { header("Location: index.php?page=" . urlencode($p)); exit; }
function makeReceiptNo($id) { return 'HMS-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT); }

$error = '';
$success = '';
$page = $_GET['page'] ?? 'dashboard';
if (isset($_GET['logout'])) { session_destroy(); header('Location: index.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'login') {
        if (($_POST['username'] ?? '') === 'admin' && ($_POST['password'] ?? '') === 'admin123') {
            session_regenerate_id(true);
            $_SESSION['logged_in'] = true;
            go('dashboard');
        } else { $error = 'Incorrect username or password.'; $page = 'login'; }
    } elseif (empty($_SESSION['logged_in'])) {
        $error = 'Please log in first.'; $page = 'login';
    } else {
        try {
            switch ($action) {
                case 'add_student':
                    $name=trim($_POST['name']??''); $email=trim($_POST['email']??'');
                    $phone=trim($_POST['phone']??''); $course=trim($_POST['course']??'');
                    if (!$name || !$email || !$phone || !$course || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new Exception('Enter all student details and a valid email.');
                    $st=$pdo->prepare("INSERT INTO students(name,email,phone,course,qr_token) VALUES(?,?,?,?,?)");
                    $st->execute([$name,$email,$phone,$course,bin2hex(random_bytes(20))]);
                    $success='Student added successfully.'; $page='students'; break;
                case 'delete_student':
                    $st=$pdo->prepare("DELETE FROM students WHERE id=?"); $st->execute([(int)$_POST['id']]);
                    $success='Student deleted.'; $page='students'; break;
                case 'add_room':
                    $n=trim($_POST['room_number']??''); $t=trim($_POST['room_type']??'');
                    $c=(int)($_POST['capacity']??0); $f=(float)($_POST['fee']??0);
                    if (!$n||!$t||$c<1||$f<0) throw new Exception('Enter valid room details.');
                    $st=$pdo->prepare("INSERT INTO rooms(room_number,room_type,capacity,fee) VALUES(?,?,?,?)");
                    $st->execute([$n,$t,$c,$f]); $success='Room added successfully.'; $page='rooms'; break;
                case 'delete_room':
                    $st=$pdo->prepare("DELETE FROM rooms WHERE id=?"); $st->execute([(int)$_POST['id']]);
                    $success='Room deleted.'; $page='rooms'; break;
                case 'allocate_room':
                    $sid=(int)($_POST['student_id']??0); $rid=(int)($_POST['room_id']??0); $date=$_POST['allocation_date']??date('Y-m-d');
                    $st=$pdo->prepare("SELECT r.capacity,(SELECT COUNT(*) FROM allocations a WHERE a.room_id=r.id) occupied FROM rooms r WHERE r.id=?");
                    $st->execute([$rid]); $r=$st->fetch();
                    if (!$r) throw new Exception('Choose a valid room.');
                    if ((int)$r['occupied'] >= (int)$r['capacity']) throw new Exception('This room is full.');
                    $st=$pdo->prepare("SELECT COUNT(*) FROM allocations WHERE student_id=?"); $st->execute([$sid]);
                    if ((int)$st->fetchColumn()>0) throw new Exception('This student already has an allocated room. Remove the old allocation first.');
                    $st=$pdo->prepare("INSERT INTO allocations(student_id,room_id,allocation_date) VALUES(?,?,?)");
                    $st->execute([$sid,$rid,$date]); $success='Room allocated successfully.'; $page='allocations'; break;
                case 'delete_allocation':
                    $st=$pdo->prepare("DELETE FROM allocations WHERE id=?"); $st->execute([(int)$_POST['id']]);
                    $success='Allocation removed.'; $page='allocations'; break;
                case 'add_payment':
                    $sid=(int)($_POST['student_id']??0); $amount=(float)($_POST['amount']??0);
                    $date=$_POST['payment_date']??date('Y-m-d'); $method=trim($_POST['payment_method']??'Cash');
                    if ($sid<1||$amount<=0) throw new Exception('Select a student and enter an amount above zero.');
                    $st=$pdo->prepare("INSERT INTO payments(student_id,amount,payment_date,payment_method) VALUES(?,?,?,?)");
                    $st->execute([$sid,$amount,$date,$method?:'Cash']); $id=(int)$pdo->lastInsertId();
                    $st=$pdo->prepare("UPDATE payments SET receipt_no=? WHERE id=?"); $st->execute([makeReceiptNo($id),$id]);
                    $success='Payment saved. Receipt number: '.makeReceiptNo($id); $page='payments'; break;
                case 'delete_payment':
                    $st=$pdo->prepare("DELETE FROM payments WHERE id=?"); $st->execute([(int)$_POST['id']]);
                    $success='Payment deleted.'; $page='payments'; break;
                case 'scan_attendance':
                    $token=trim($_POST['qr_token']??''); $type=$_POST['attendance_type']??'CHECK-IN';
                    if (!in_array($type,['CHECK-IN','CHECK-OUT'],true)) throw new Exception('Invalid attendance type.');
                    $st=$pdo->prepare("SELECT id FROM students WHERE qr_token=?"); $st->execute([$token]); $sid=$st->fetchColumn();
                    if (!$sid) throw new Exception('QR code not recognized. Open the student QR card and scan again.');
                    $st=$pdo->prepare("INSERT INTO attendance(student_id,attendance_type,scanned_at) VALUES(?,?,NOW())");
                    $st->execute([(int)$sid,$type]); $success=$type.' recorded successfully.'; $page='attendance'; break;
                case 'add_complaint':
                    $sid=(int)($_POST['student_id']??0); $sub=trim($_POST['subject']??''); $msg=trim($_POST['message']??'');
                    if ($sid<1||!$sub||!$msg) throw new Exception('Fill in the student, subject and complaint details.');
                    $st=$pdo->prepare("INSERT INTO complaints(student_id,subject,message) VALUES(?,?,?)");
                    $st->execute([$sid,$sub,$msg]); $success='Complaint/request submitted.'; $page='complaints'; break;
                case 'update_complaint':
                    $status=$_POST['status']??'Pending';
                    if (!in_array($status,['Pending','In Progress','Resolved'],true)) throw new Exception('Invalid complaint status.');
                    $st=$pdo->prepare("UPDATE complaints SET status=? WHERE id=?"); $st->execute([$status,(int)$_POST['id']]);
                    $success='Complaint status updated.'; $page='complaints'; break;
                case 'add_announcement':
                    $title=trim($_POST['title']??''); $msg=trim($_POST['message']??'');
                    if (!$title||!$msg) throw new Exception('Enter announcement title and message.');
                    $st=$pdo->prepare("INSERT INTO announcements(title,message) VALUES(?,?)"); $st->execute([$title,$msg]);
                    $success='Announcement published.'; $page='announcements'; break;
                case 'delete_announcement':
                    $st=$pdo->prepare("DELETE FROM announcements WHERE id=?"); $st->execute([(int)$_POST['id']]);
                    $success='Announcement deleted.'; $page='announcements'; break;
            }
        } catch (Throwable $e) {
            $error = ($e instanceof PDOException && strpos($e->getMessage(),'Duplicate')!==false)
                ? 'This room number or record already exists.' : $e->getMessage();
        }
    }
}

$loggedIn=!empty($_SESSION['logged_in']);
if (!$loggedIn) $page='login';

$students=$pdo->query("SELECT * FROM students ORDER BY id DESC")->fetchAll();
$rooms=$pdo->query("SELECT r.*,(SELECT COUNT(*) FROM allocations a WHERE a.room_id=r.id) occupied FROM rooms r ORDER BY r.room_number")->fetchAll();
$allocations=$pdo->query("SELECT a.*,s.name student_name,r.room_number FROM allocations a JOIN students s ON s.id=a.student_id JOIN rooms r ON r.id=a.room_id ORDER BY a.id DESC")->fetchAll();
$payments=$pdo->query("SELECT p.*,s.name student_name FROM payments p JOIN students s ON s.id=p.student_id ORDER BY p.id DESC")->fetchAll();
$attendance=$pdo->query("SELECT a.*,s.name student_name,s.course FROM attendance a JOIN students s ON s.id=a.student_id ORDER BY a.id DESC LIMIT 200")->fetchAll();
$complaints=$pdo->query("SELECT c.*,s.name student_name FROM complaints c JOIN students s ON s.id=c.student_id ORDER BY c.id DESC")->fetchAll();
$announcements=$pdo->query("SELECT * FROM announcements ORDER BY id DESC")->fetchAll();
$totalPayments=(float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments")->fetchColumn();

if ($page==='receipt' && $loggedIn && isset($_GET['id'])) {
    $st=$pdo->prepare("SELECT p.*,s.name student_name,s.course,s.phone,s.email FROM payments p JOIN students s ON s.id=p.student_id WHERE p.id=?");
    $st->execute([(int)$_GET['id']]); $receipt=$st->fetch();
    if (!$receipt) { http_response_code(404); die('Receipt not found.'); }
    ?>
    <!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Fee Receipt</title>
    <style>body{font-family:Arial;background:#f1f5f9;padding:25px;color:#172033}.receipt{max-width:700px;margin:20px auto;background:white;padding:35px;border:1px solid #cbd5e1}.top{text-align:center;border-bottom:2px solid #1e3a8a;padding-bottom:18px}.row{display:flex;justify-content:space-between;border-bottom:1px solid #e2e8f0;padding:13px 0}.amount{font-size:24px;font-weight:bold}.actions{text-align:center;margin:20px}.btn{background:#2563eb;color:white;border:0;padding:11px 18px;border-radius:6px;cursor:pointer;text-decoration:none}@media print{body{background:white;padding:0}.receipt{border:0;margin:0 auto}.actions{display:none}}</style></head><body>
    <div class="receipt"><div class="top"><h1>HOSTEL MANAGEMENT SYSTEM</h1><p>OFFICIAL FEE PAYMENT RECEIPT</p></div>
    <div class="row"><b>Receipt No.</b><span><?=h($receipt['receipt_no'])?></span></div>
    <div class="row"><b>Payment Date</b><span><?=h($receipt['payment_date'])?></span></div>
    <div class="row"><b>Student Name</b><span><?=h($receipt['student_name'])?></span></div>
    <div class="row"><b>Course</b><span><?=h($receipt['course'])?></span></div>
    <div class="row"><b>Phone</b><span><?=h($receipt['phone'])?></span></div>
    <div class="row"><b>Payment Method</b><span><?=h($receipt['payment_method'])?></span></div>
    <div class="row"><b>Amount Paid</b><span class="amount">鈧 <?=number_format((float)$receipt['amount'],2)?></span></div>
    <p style="margin-top:35px">This is a computer-generated receipt for the demo payment recorded in the Hostel Management System.</p><p style="text-align:right;margin-top:45px">Authorized Signature</p></div>
    <div class="actions"><button class="btn" onclick="window.print()">Download / Save as PDF</button> <a class="btn" href="index.php?page=payments">Back</a></div>
    </body></html><?php exit;
}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hostel Management System</title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:Arial,sans-serif;background:#f1f5f9;color:#172033}
header{background:linear-gradient(120deg,#111827,#1e3a8a);color:white;padding:23px 5%;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap}
header h1{margin:0;font-size:27px}header p{margin:7px 0 0;color:#dbeafe}
.wrap{max-width:1250px;margin:25px auto;padding:0 18px}nav{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px}
nav a{background:white;color:#172033;text-decoration:none;padding:11px 13px;border:1px solid #e2e8f0;border-radius:7px;font-size:14px}
nav a.active,nav a:hover{background:#2563eb;color:white}.card,.stat{background:white;border:1px solid #e2e8f0;border-radius:12px;padding:21px;margin-bottom:20px;box-shadow:0 4px 14px #0f172a08}
.card h2{margin-top:0}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px;margin-bottom:20px}
.stat span{color:#64748b}.stat strong{display:block;font-size:27px;margin-top:9px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(205px,1fr));gap:13px}
label{display:block;font-weight:bold;font-size:14px;margin-bottom:7px}input,select,textarea{width:100%;padding:11px;border:1px solid #cbd5e1;border-radius:7px;margin-bottom:14px;font-size:15px}
textarea{min-height:100px;resize:vertical}.btn{display:inline-block;background:#2563eb;color:white;padding:10px 14px;border:0;border-radius:7px;cursor:pointer;text-decoration:none;font-size:14px}
.btn.danger{background:#dc2626;padding:7px 10px}.btn.secondary{background:#475569}.btn.green{background:#15803d}
table{border-collapse:collapse;width:100%;min-width:650px}th,td{text-align:left;padding:11px;border-bottom:1px solid #e2e8f0;font-size:14px;vertical-align:top}th{background:#f8fafc}
.table-wrap{overflow-x:auto}.alert{padding:13px;border-radius:8px;margin-bottom:16px}.ok{background:#dcfce7;color:#166534}.err{background:#fee2e2;color:#991b1b}
.muted{color:#64748b;font-size:14px}.login{max-width:430px;margin:45px auto}.login .btn{width:100%}
.qr-card{display:inline-block;border:1px solid #e2e8f0;border-radius:10px;padding:14px;margin:8px;text-align:center;width:210px;vertical-align:top}.qr{margin:10px auto;min-height:130px;display:flex;justify-content:center;align-items:center}
.status{padding:5px 9px;border-radius:20px;background:#fef3c7;color:#92400e;font-size:12px}.status.Resolved{background:#dcfce7;color:#166534}
.announcement{border-left:4px solid #2563eb;background:#f8fafc;padding:14px;margin:12px 0;border-radius:7px}
footer{text-align:center;color:#64748b;padding:20px}@media(max-width:600px){header h1{font-size:21px}.card{padding:15px}}
</style>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
</head><body>
<header><div><h1>Hostel Management System</h1><p>Smart Digital Hostel Portal</p></div><?php if($loggedIn): ?><a class="btn secondary" href="?logout=1">Logout</a><?php endif; ?></header>
<div class="wrap">
<?php if($error): ?><div class="alert err"><?=h($error)?></div><?php endif; ?>
<?php if($success): ?><div class="alert ok"><?=h($success)?></div><?php endif; ?>
<?php if(!$loggedIn): ?>
<div class="card login"><h2>Admin Login</h2><p class="muted">Sign in to manage hostel records.</p>
<form method="post"><input type="hidden" name="action" value="login"><label>Username</label><input name="username" required placeholder="Enter username"><label>Password</label><input type="password" name="password" required placeholder="Enter password"><button class="btn">Login</button></form>
<p class="muted">Demo login: <b>admin</b> / <b>admin123</b></p></div>
<?php else: ?>
<nav><?php $menus=['dashboard'=>'Dashboard','students'=>'Students','rooms'=>'Rooms','allocations'=>'Room Allocation','payments'=>'Fee Payments','attendance'=>'QR Attendance','complaints'=>'Complaints / Requests','announcements'=>'Announcements']; foreach($menus as $k=>$v): ?><a class="<?=($page===$k?'active':'')?>" href="?page=<?=h($k)?>"><?=h($v)?></a><?php endforeach; ?></nav>

<?php if($page==='dashboard'): ?>
<div class="stats">
<div class="stat"><span>Total Students</span><strong><?=count($students)?></strong></div><div class="stat"><span>Total Rooms</span><strong><?=count($rooms)?></strong></div>
<div class="stat"><span>Room Allocations</span><strong><?=count($allocations)?></strong></div><div class="stat"><span>Total Fee Collected</span><strong>鈧 <?=number_format($totalPayments,2)?></strong></div>
<div class="stat"><span>Complaints Pending</span><strong><?=count(array_filter($complaints,fn($c)=>$c['status']!=='Resolved'))?></strong></div><div class="stat"><span>Attendance Records</span><strong><?=count($attendance)?></strong></div>
</div><div class="card"><h2>Welcome, Admin!</h2><p>Manage students, rooms, room allocation, fee payments, gate attendance, complaints, requests and digital announcements from one portal.</p></div>
<div class="card"><h2>Latest Announcements</h2><?php if(!$announcements): ?><p class="muted">No announcements published.</p><?php endif; ?><?php foreach(array_slice($announcements,0,4) as $a): ?><div class="announcement"><b><?=h($a['title'])?></b><p><?=nl2br(h($a['message']))?></p><small class="muted"><?=h($a['posted_at'])?></small></div><?php endforeach; ?></div>

<?php elseif($page==='students'): ?>
<div class="card"><h2>Add Student</h2><form method="post"><input type="hidden" name="action" value="add_student"><div class="grid">
<div><label>Full Name</label><input name="name" required></div><div><label>Email</label><input type="email" name="email" required></div><div><label>Phone</label><input name="phone" required></div><div><label>Course / Class</label><input name="course" required></div></div><button class="btn">Add Student</button></form></div>
<div class="card"><h2>Student Records & QR Digital ID</h2><p class="muted">Each student receives a unique QR code. Print or save the QR card and scan it at the hostel gate.</p>
<div class="table-wrap"><table><tr><th>ID</th><th>Name</th><th>Email</th><th>Phone</th><th>Course</th><th>QR Digital ID</th><th>Action</th></tr>
<?php if(!$students): ?><tr><td colspan="7">No students added yet.</td></tr><?php endif; foreach($students as $s): ?>
<tr><td><?=h($s['id'])?></td><td><?=h($s['name'])?></td><td><?=h($s['email'])?></td><td><?=h($s['phone'])?></td><td><?=h($s['course'])?></td>
<td><button class="btn secondary" type="button" onclick="showQR('qr<?=h($s['id'])?>','<?=h($s['qr_token'])?>')">Show QR</button><div id="qr<?=h($s['id'])?>" class="qr" style="display:none"></div></td>
<td><form method="post" onsubmit="return confirm('Delete this student and related records?')"><input type="hidden" name="action" value="delete_student"><input type="hidden" name="id" value="<?=h($s['id'])?>"><button class="btn danger">Delete</button></form></td></tr><?php endforeach; ?></table></div></div>

<?php elseif($page==='rooms'): ?>
<div class="card"><h2>Add Room</h2><form method="post"><input type="hidden" name="action" value="add_room"><div class="grid">
<div><label>Room Number</label><input name="room_number" required></div><div><label>Room Type</label><select name="room_type" required><option value="">Choose type</option><option>Single</option><option>Double</option><option>Triple</option><option>Shared</option></select></div>
<div><label>Capacity</label><input type="number" name="capacity" min="1" required></div><div><label>Monthly Fee (鈧 )</label><input type="number" name="fee" min="0" step="0.01" required></div></div><button class="btn">Add Room</button></form></div>
<div class="card"><h2>Room Records & Availability</h2><div class="table-wrap"><table><tr><th>ID</th><th>Room No.</th><th>Type</th><th>Capacity</th><th>Occupied</th><th>Available Beds</th><th>Monthly Fee</th><th>Action</th></tr>
<?php foreach($rooms as $r): ?><tr><td><?=h($r['id'])?></td><td><?=h($r['room_number'])?></td><td><?=h($r['room_type'])?></td><td><?=h($r['capacity'])?></td><td><?=h($r['occupied'])?></td><td><?=max(0,(int)$r['capacity']-(int)$r['occupied'])?></td><td>鈧 <?=number_format((float)$r['fee'],2)?></td><td><form method="post" onsubmit="return confirm('Delete this room?')"><input type="hidden" name="action" value="delete_room"><input type="hidden" name="id" value="<?=h($r['id'])?>"><button class="btn danger">Delete</button></form></td></tr><?php endforeach; ?></table></div></div>

<?php elseif($page==='allocations'): ?>
<div class="card"><h2>Allocate Room</h2><?php if(!$students||!$rooms): ?><p class="muted">First add at least one student and one room.</p><?php else: ?>
<form method="post"><input type="hidden" name="action" value="allocate_room"><div class="grid"><div><label>Student</label><select name="student_id" required><?php foreach($students as $s): ?><option value="<?=h($s['id'])?>"><?=h($s['name'])?></option><?php endforeach; ?></select></div>
<div><label>Available Room</label><select name="room_id" required><?php $available=0; foreach($rooms as $r): if((int)$r['occupied']<(int)$r['capacity']): $available++; ?><option value="<?=h($r['id'])?>"><?=h($r['room_number'])?> - <?=h($r['room_type'])?> (<?=h($r['occupied'])?>/<?=h($r['capacity'])?>)</option><?php endif; endforeach; ?></select><?php if(!$available): ?><small class="muted">No available beds.</small><?php endif; ?></div>
<div><label>Allocation Date</label><input type="date" name="allocation_date" value="<?=date('Y-m-d')?>" required></div></div><button class="btn" <?=!$available?'disabled':''?>>Allocate Room</button></form><?php endif; ?></div>
<div class="card"><h2>Room Allocation Records</h2><div class="table-wrap"><table><tr><th>ID</th><th>Student</th><th>Room</th><th>Date</th><th>Action</th></tr><?php if(!$allocations): ?><tr><td colspan="5">No allocations yet.</td></tr><?php endif; foreach($allocations as $a): ?><tr><td><?=h($a['id'])?></td><td><?=h($a['student_name'])?></td><td><?=h($a['room_number'])?></td><td><?=h($a['allocation_date'])?></td><td><form method="post" onsubmit="return confirm('Remove allocation?')"><input type="hidden" name="action" value="delete_allocation"><input type="hidden" name="id" value="<?=h($a['id'])?>"><button class="btn danger">Remove</button></form></td></tr><?php endforeach; ?></table></div></div>

<?php elseif($page==='payments'): ?>
<div class="card"><h2>Record Fee Payment (Demo)</h2><?php if(!$students): ?><p class="muted">Add a student first.</p><?php else: ?><form method="post"><input type="hidden" name="action" value="add_payment"><div class="grid"><div><label>Student</label><select name="student_id" required><?php foreach($students as $s): ?><option value="<?=h($s['id'])?>"><?=h($s['name'])?></option><?php endforeach; ?></select></div>
<div><label>Amount (鈧 )</label><input type="number" name="amount" min="0.01" step="0.01" required></div><div><label>Payment Date</label><input type="date" name="payment_date" value="<?=date('Y-m-d')?>" required></div><div><label>Payment Method</label><select name="payment_method"><option>Cash</option><option>UPI (Demo)</option><option>Card (Demo)</option><option>Bank Transfer (Demo)</option></select></div></div><button class="btn">Save Demo Payment</button></form><?php endif; ?></div>
<div class="card"><h2>Fee Payment Records</h2><div class="table-wrap"><table><tr><th>ID</th><th>Receipt No.</th><th>Student</th><th>Amount</th><th>Date</th><th>Method</th><th>Receipt</th></tr><?php if(!$payments): ?><tr><td colspan="7">No payments recorded.</td></tr><?php endif; foreach($payments as $p): ?><tr><td><?=h($p['id'])?></td><td><?=h($p['receipt_no'])?></td><td><?=h($p['student_name'])?></td><td>鈧 <?=number_format((float)$p['amount'],2)?></td><td><?=h($p['payment_date'])?></td><td><?=h($p['payment_method'])?></td><td><a class="btn green" target="_blank" href="?page=receipt&id=<?=h($p['id'])?>">View / PDF</a></td></tr><?php endforeach; ?></table></div><p><b>Total collected: 鈧 <?=number_format($totalPayments,2)?></b></p><p class="muted">Demo record only. No real bank, UPI or card transaction is processed. Use the receipt page's Print / Save as PDF option.</p></div>

<?php elseif($page==='attendance'): ?>
<div class="card"><h2>QR Attendance 鈥  Authorized Hostel Gate</h2><p class="muted">Use the gate scanner on a device with a camera. Camera access requires HTTPS or localhost. Alternatively, enter the QR token manually.</p>
<div class="grid"><div><label>Attendance Type</label><select id="attendanceType"><option value="CHECK-IN">Check-in</option><option value="CHECK-OUT">Check-out</option></select><button class="btn" type="button" onclick="startScanner()">Start Gate Scanner</button> <button class="btn secondary" type="button" onclick="stopScanner()">Stop Scanner</button><div id="reader" style="max-width:420px;margin-top:15px"></div></div>
<div><form method="post" id="scanForm"><input type="hidden" name="action" value="scan_attendance"><input type="hidden" name="attendance_type" id="manualType" value="CHECK-IN"><label>QR Token (manual backup)</label><input name="qr_token" id="manualToken" required placeholder="Scan QR or paste token"><button class="btn green">Record Attendance</button></form></div></div></div>
<div class="card"><h2>Attendance / Check-in & Check-out Log</h2><div class="table-wrap"><table><tr><th>ID</th><th>Student</th><th>Course</th><th>Type</th><th>Date & Time</th><th>Scanned By</th></tr><?php if(!$attendance): ?><tr><td colspan="6">No attendance records yet.</td></tr><?php endif; foreach($attendance as $a): ?><tr><td><?=h($a['id'])?></td><td><?=h($a['student_name'])?></td><td><?=h($a['course'])?></td><td><?=h($a['attendance_type'])?></td><td><?=h($a['scanned_at'])?></td><td><?=h($a['scanned_by'])?></td></tr><?php endforeach; ?></table></div></div>

<?php elseif($page==='complaints'): ?>
<div class="card"><h2>Student Complaint / Request Form</h2><?php if(!$students): ?><p class="muted">Add a student before submitting a complaint.</p><?php else: ?><form method="post"><input type="hidden" name="action" value="add_complaint"><div class="grid"><div><label>Student</label><select name="student_id" required><?php foreach($students as $s): ?><option value="<?=h($s['id'])?>"><?=h($s['name'])?></option><?php endforeach; ?></select></div><div><label>Subject</label><input name="subject" required placeholder="e.g. Water supply issue"></div></div><label>Complaint / Request Details</label><textarea name="message" required placeholder="Write your complaint or request..."></textarea><button class="btn">Submit Complaint / Request</button></form><?php endif; ?></div>
<div class="card"><h2>Complaints & Requests 鈥  Warden Management</h2><div class="table-wrap"><table><tr><th>ID</th><th>Student</th><th>Subject</th><th>Details</th><th>Submitted</th><th>Status</th><th>Update</th></tr><?php if(!$complaints): ?><tr><td colspan="7">No complaints or requests submitted.</td></tr><?php endif; foreach($complaints as $c): ?><tr><td><?=h($c['id'])?></td><td><?=h($c['student_name'])?></td><td><?=h($c['subject'])?></td><td><?=nl2br(h($c['message']))?></td><td><?=h($c['created_at'])?></td><td><span class="status <?=h($c['status'])?>"><?=h($c['status'])?></span></td><td><form method="post"><input type="hidden" name="action" value="update_complaint"><input type="hidden" name="id" value="<?=h($c['id'])?>"><select name="status"><option <?=($c['status']==='Pending'?'selected':'')?>>Pending</option><option <?=($c['status']==='In Progress'?'selected':'')?>>In Progress</option><option <?=($c['status']==='Resolved'?'selected':'')?>>Resolved</option></select><button class="btn">Update</button></form></td></tr><?php endforeach; ?></table></div></div>

<?php elseif($page==='announcements'): ?>
<div class="card"><h2>Publish Digital Announcement</h2><form method="post"><input type="hidden" name="action" value="add_announcement"><label>Announcement Title</label><input name="title" required placeholder="e.g. Hostel meeting notice"><label>Message</label><textarea name="message" required placeholder="Write announcement for hostel students..."></textarea><button class="btn">Publish Announcement</button></form></div>
<div class="card"><h2>Published Announcements</h2><?php if(!$announcements): ?><p class="muted">No announcements yet.</p><?php endif; foreach($announcements as $a): ?><div class="announcement"><h3><?=h($a['title'])?></h3><p><?=nl2br(h($a['message']))?></p><small class="muted"><?=h($a['posted_at'])?></small><form method="post" style="margin-top:10px" onsubmit="return confirm('Delete this announcement?')"><input type="hidden" name="action" value="delete_announcement"><input type="hidden" name="id" value="<?=h($a['id'])?>"><button class="btn danger">Delete</button></form></div><?php endforeach; ?></div>
<?php else: ?><div class="card"><h2>Page not found</h2><a href="?page=dashboard">Back to Dashboard</a></div><?php endif; ?>
<?php endif; ?></div><footer>Hostel Management System | Academic Project | PHP & MySQL</footer>
<script>
function showQR(id, token) {
    const el=document.getElementById(id);
    if(el.style.display==='none'){el.style.display='flex';el.innerHTML='';new QRCode(el,{text:token,width:128,height:128});}
    else el.style.display='none';
}
let scanner=null, scanning=false;
function startScanner(){
    if(typeof Html5Qrcode==='undefined'){alert('QR scanner library could not load. Check internet connection or use manual token entry.');return;}
    if(scanning)return;
    scanner=new Html5Qrcode('reader');
    scanner.start({facingMode:'environment'},{fps:10,qrbox:{width:230,height:230}},decoded=>{
        document.getElementById('manualToken').value=decoded.trim();
        document.getElementById('manualType').value=document.getElementById('attendanceType').value;
        stopScanner();
        document.getElementById('scanForm').submit();
    }).then(()=>{scanning=true;}).catch(err=>alert('Camera could not start: '+err));
}
function stopScanner(){if(scanner&&scanning){scanner.stop().then(()=>{scanning=false;}).catch(()=>{scanning=false;});}}
document.getElementById('attendanceType')?.addEventListener('change',e=>{document.getElementById('manualType').value=e.target.value;});
</script></body></html>