<?php
// index.php - Single-file YouTube-like prototype
// DB credentials (you provided)
$db_host = "localhost";
$db_name = "db65joszhotfcu";
$db_user = "ubqvks9g3gmdx";
$db_pass = "dbmsjkefet22";

session_start();
$mysqli = new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($mysqli->connect_errno) { die("DB connect error: " . $mysqli->connect_error); }
$mysqli->set_charset("utf8mb4");

// Create tables if not exist
function create_tables($m) {
    $queries = [
        "CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(100) UNIQUE NOT NULL,
            email VARCHAR(255) UNIQUE NOT NULL,
            password VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
        "CREATE TABLE IF NOT EXISTS videos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT,
            filename VARCHAR(255) NOT NULL,
            thumbnail VARCHAR(255) DEFAULT NULL,
            views INT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
        "CREATE TABLE IF NOT EXISTS likes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            video_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (user_id, video_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
        "CREATE TABLE IF NOT EXISTS comments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            video_id INT NOT NULL,
            comment TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (video_id) REFERENCES videos(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
        "CREATE TABLE IF NOT EXISTS subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            subscriber_id INT NOT NULL,
            channel_id INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (subscriber_id, channel_id),
            FOREIGN KEY (subscriber_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (channel_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
    ];
    foreach ($queries as $q) $m->query($q);
}
create_tables($mysqli);

// Helpers
function is_logged() { return !empty($_SESSION['user_id']); }
function current_user_id() { return $_SESSION['user_id'] ?? null; }
function h($s){ return htmlspecialchars($s, ENT_QUOTES); }
function csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function check_csrf($token) { return hash_equals($_SESSION['csrf'] ?? '', $token ?? ''); }

// Basic routing using 'action' & 'id'
$action = $_GET['action'] ?? 'home';

// Handle forms & actions (register, login, logout, upload, edit, delete, like, comment, subscribe, search)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // REGISTER
    if ($action === 'register') {
        if (!check_csrf($_POST['csrf'] ?? '')) { $error = "Invalid CSRF token."; }
        else {
            $username = trim($_POST['username']);
            $email = trim($_POST['email']);
            $password = $_POST['password'];
            if (!$username || !$email || !$password) $error = "Fill all fields.";
            else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $mysqli->prepare("INSERT INTO users (username,email,password) VALUES (?,?,?)");
                $stmt->bind_param("sss", $username, $email, $hash);
                if ($stmt->execute()) {
                    $_SESSION['user_id'] = $stmt->insert_id;
                    header("Location: index.php"); exit;
                } else $error = "Register failed: " . $mysqli->error;
            }
        }
    }

    // LOGIN
    if ($action === 'login') {
        if (!check_csrf($_POST['csrf'] ?? '')) { $error = "Invalid CSRF token."; }
        else {
            $email = trim($_POST['email']);
            $password = $_POST['password'];
            $stmt = $mysqli->prepare("SELECT id,password FROM users WHERE email=? LIMIT 1");
            $stmt->bind_param("s", $email); $stmt->execute(); $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                if (password_verify($password, $row['password'])) {
                    $_SESSION['user_id'] = $row['id'];
                    header("Location: index.php"); exit;
                } else $error = "Invalid credentials.";
            } else $error = "Invalid credentials.";
        }
    }

    // LOGOUT
    if ($action === 'logout') {
        session_destroy();
        session_start();
        header("Location: index.php"); exit;
    }

    // UPLOAD
    if ($action === 'upload') {
        if (!is_logged()) { $error = "Login required."; }
        elseif (!check_csrf($_POST['csrf'] ?? '')) { $error = "Invalid CSRF token."; }
        else {
            $title = trim($_POST['title']);
            $desc = trim($_POST['description']);
            // file checks
            if (!isset($_FILES['video']) || $_FILES['video']['error'] !== UPLOAD_ERR_OK) { $error = "Video upload failed."; }
            else {
                $afile = $_FILES['video'];
                $allowedExt = ['mp4','webm','ogg','mov','mkv'];
                $ext = strtolower(pathinfo($afile['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, $allowedExt)) $error = "Video type not allowed.";
                elseif ($afile['size'] > 200*1024*1024) $error = "File too large (max 200MB).";
                else {
                    $newname = uniqid("vid_") . "." . $ext;
                    $dest = __DIR__ . "/uploads/" . $newname;
                    if (!move_uploaded_file($afile['tmp_name'], $dest)) $error = "Failed to move uploaded file.";
                    else {
                        $thumb_name = null;
                        // handle thumbnail optional
                        if (!empty($_FILES['thumb']['name']) && $_FILES['thumb']['error'] === UPLOAD_ERR_OK) {
                            $tfile = $_FILES['thumb'];
                            $t_ext = strtolower(pathinfo($tfile['name'], PATHINFO_EXTENSION));
                            if (in_array($t_ext, ['jpg','jpeg','png','gif'])) {
                                $tn = uniqid("thumb_") . "." . $t_ext;
                                move_uploaded_file($tfile['tmp_name'], __DIR__ . "/thumbs/" . $tn);
                                $thumb_name = $tn;
                            }
                        }
                        $stmt = $mysqli->prepare("INSERT INTO videos (user_id,title,description,filename,thumbnail) VALUES (?,?,?,?,?)");
                        $uid = current_user_id();
                        $stmt->bind_param("issss", $uid, $title, $desc, $newname, $thumb_name);
                        if ($stmt->execute()) {
                            header("Location: index.php?action=watch&id=" . $stmt->insert_id); exit;
                        } else $error = "DB error: " . $mysqli->error;
                    }
                }
            }
        }
    }

    // EDIT VIDEO
    if ($action === 'edit' && isset($_GET['id'])) {
        $vid = (int)$_GET['id'];
        if (!is_logged()) $error = "Login required.";
        elseif (!check_csrf($_POST['csrf'] ?? '')) $error = "Invalid CSRF token.";
        else {
            $title = trim($_POST['title']);
            $desc = trim($_POST['description']);
            // ensure ownership
            $stmt = $mysqli->prepare("SELECT user_id FROM videos WHERE id=?");
            $stmt->bind_param("i",$vid); $stmt->execute(); $r = $stmt->get_result();
            if ($row = $r->fetch_assoc()) {
                if ($row['user_id'] != current_user_id()) $error = "Not allowed.";
                else {
                    $stmt2 = $mysqli->prepare("UPDATE videos SET title=?,description=? WHERE id=?");
                    $stmt2->bind_param("ssi",$title,$desc,$vid);
                    if ($stmt2->execute()) { header("Location: index.php?action=watch&id=$vid"); exit; }
                    else $error = "Update failed.";
                }
            } else $error = "Video not found.";
        }
    }

    // DELETE VIDEO
    if ($action === 'delete' && isset($_POST['id'])) {
        $vid = (int)$_POST['id'];
        if (!is_logged()) $error = "Login required.";
        elseif (!check_csrf($_POST['csrf'] ?? '')) $error = "Invalid CSRF token.";
        else {
            // ensure ownership and delete files
            $stmt = $mysqli->prepare("SELECT user_id,filename,thumbnail FROM videos WHERE id=?");
            $stmt->bind_param("i",$vid); $stmt->execute(); $r = $stmt->get_result();
            if ($row = $r->fetch_assoc()) {
                if ($row['user_id'] != current_user_id()) $error = "Not allowed.";
                else {
                    $mysqli->query("DELETE FROM videos WHERE id=$vid");
                    @unlink(__DIR__ . "/uploads/" . $row['filename']);
                    if ($row['thumbnail']) @unlink(__DIR__ . "/thumbs/" . $row['thumbnail']);
                    header("Location: index.php"); exit;
                }
            } else $error = "Video not found.";
        }
    }

    // LIKE
    if ($action === 'like' && isset($_POST['id'])) {
        if (!is_logged()) { $error = "Login required."; }
        else {
            $vid = (int)$_POST['id'];
            $uid = current_user_id();
            $stmt = $mysqli->prepare("INSERT IGNORE INTO likes (user_id,video_id) VALUES (?,?)");
            $stmt->bind_param("ii",$uid,$vid); $stmt->execute();
            header("Location: index.php?action=watch&id=$vid"); exit;
        }
    }

    // COMMENT
    if ($action === 'comment' && isset($_POST['id'])) {
        if (!is_logged()) { $error = "Login required."; }
        elseif (!check_csrf($_POST['csrf'] ?? '')) $error = "Invalid CSRF token.";
        else {
            $vid = (int)$_POST['id'];
            $c = trim($_POST['comment']);
            if ($c) {
                $stmt = $mysqli->prepare("INSERT INTO comments (user_id,video_id,comment) VALUES (?,?,?)");
                $uid = current_user_id();
                $stmt->bind_param("iis",$uid,$vid,$c); $stmt->execute();
            }
            header("Location: index.php?action=watch&id=$vid"); exit;
        }
    }

    // SUBSCRIBE / UNSUBSCRIBE
    if ($action === 'subscribe' && isset($_POST['channel_id'])) {
        if (!is_logged()) $error = "Login required.";
        else {
            $cid = (int)$_POST['channel_id'];
            $sid = current_user_id();
            if ($sid == $cid) { header("Location: index.php?action=profile&id=$cid"); exit; }
            $stmt = $mysqli->prepare("INSERT IGNORE INTO subscriptions (subscriber_id,channel_id) VALUES (?,?)");
            $stmt->bind_param("ii",$sid,$cid); $stmt->execute();
            header("Location: index.php?action=profile&id=$cid"); exit;
        }
    }
}

// Utility: fetch basic user info
function user_by_id($m, $id) {
    $stmt = $m->prepare("SELECT id,username FROM users WHERE id=? LIMIT 1");
    $stmt->bind_param("i",$id); $stmt->execute(); $r = $stmt->get_result();
    return $r->fetch_assoc() ?: null;
}

// Render HTML header
function render_header($title = "MyTube Prototype") {
    ?>
    <!doctype html>
    <html>
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width,initial-scale=1">
      <title><?=h($title)?></title>
      <style>
        body{font-family: Arial,Helvetica,sans-serif;margin:0;background:#f3f4f6;color:#111}
        header{background:#111;color:#fff;padding:14px 18px;display:flex;align-items:center;gap:12px}
        .logo{font-weight:700}
        nav a{color:#fff;margin-right:10px;text-decoration:none}
        main{padding:16px;max-width:1100px;margin:0 auto}
        .grid{display:flex;gap:16px;flex-wrap:wrap}
        .card{background:#fff;padding:10px;border-radius:8px;box-shadow:0 1px 4px rgba(0,0,0,.08);width:320px}
        .thumb{width:100%;height:180px;background:#000;object-fit:cover;border-radius:6px}
        form{display:flex;flex-direction:column;gap:8px}
        input,textarea,select,button{padding:8px;border:1px solid #ddd;border-radius:6px}
        .small{font-size:13px}
        .meta{color:#666;font-size:13px}
        .actions{display:flex;gap:8px;align-items:center}
        .video-player{max-width:800px;margin-bottom:12px}
        footer{padding:12px;text-align:center;color:#666}
      </style>
    </head>
    <body>
    <header>
      <div class="logo">MyTube</div>
      <nav>
        <a href="index.php">Home</a>
        <a href="index.php?action=upload">Upload</a>
      </nav>
      <div style="margin-left:auto">
        <?php if(is_logged()): 
            $u = user_by_id($GLOBALS['mysqli'], current_user_id()); ?>
            <span style="margin-right:8px">Hi, <?=h($u['username'])?></span>
            <a href="index.php?action=profile&id=<?=current_user_id()?>" style="color:#fff;margin-right:8px">Profile</a>
            <a href="index.php?action=logout" style="color:#fff">Logout</a>
        <?php else: ?>
            <a href="index.php?action=login" style="color:#fff;margin-right:8px">Login</a>
            <a href="index.php?action=register" style="color:#fff">Register</a>
        <?php endif; ?>
      </div>
    </header>
    <main>
    <?php
}

// Footer
function render_footer() {
    ?>
    <footer>
      Prototype — not for production. Make sure uploads/ and thumbs/ are writable.
    </footer>
    </main></body></html>
    <?php
}

// --- PAGES --- //
if ($action === 'home') {
    render_header("Home - MyTube");
    // search bar
    $q = $_GET['q'] ?? '';
    ?>
    <form method="get" action="index.php" style="margin-bottom:12px;display:flex;gap:8px">
      <input type="hidden" name="action" value="home">
      <input name="q" placeholder="Search videos or creators..." value="<?=h($q)?>" style="flex:1">
      <button>Search</button>
    </form>
    <?php
    // get videos: if search present, filter; else trending (by views desc) + recent
    if ($q) {
        $like = "%$q%";
        $stmt = $mysqli->prepare("SELECT v.*, u.username FROM videos v JOIN users u ON v.user_id=u.id WHERE v.title LIKE ? OR v.description LIKE ? OR u.username LIKE ? ORDER BY v.created_at DESC LIMIT 100");
        $stmt->bind_param("sss",$like,$like,$like);
        $stmt->execute(); $res = $stmt->get_result();
        echo "<h3>Search results for " . h($q) . "</h3>";
    } else {
        $res = $mysqli->query("SELECT v.*, u.username FROM videos v JOIN users u ON v.user_id=u.id ORDER BY v.views DESC, v.created_at DESC LIMIT 24");
        echo "<h3>Trending</h3>";
    }
    echo "<div class='grid'>";
    while ($row = $res->fetch_assoc()) {
        $thumb = $row['thumbnail'] ? "thumbs/".h($row['thumbnail']) : "https://via.placeholder.com/320x180?text=VIDEO";
        ?>
        <div class="card">
          <a href="index.php?action=watch&id=<?= $row['id'] ?>"><img src="<?= $thumb ?>" alt="" class="thumb"></a>
          <div style="padding-top:8px">
            <a href="index.php?action=watch&id=<?= $row['id'] ?>"><strong><?= h($row['title']) ?></strong></a>
            <div class="meta small"><?= h($row['username']) ?> • <?= (int)$row['views'] ?> views</div>
          </div>
        </div>
        <?php
    }
    echo "</div>";
    render_footer();
    exit;
}

// REGISTER form
if ($action === 'register') {
    render_header("Register - MyTube");
    if (!empty($error)) echo "<div style='color:red'>".h($error)."</div>";
    ?>
    <form method="post" action="index.php?action=register">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input name="username" placeholder="Username" required>
      <input name="email" type="email" placeholder="Email" required>
      <input name="password" type="password" placeholder="Password" required>
      <button>Register</button>
    </form>
    <?php render_footer(); exit;
}

// LOGIN form
if ($action === 'login') {
    render_header("Login - MyTube");
    if (!empty($error)) echo "<div style='color:red'>".h($error)."</div>";
    ?>
    <form method="post" action="index.php?action=login">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input name="email" type="email" placeholder="Email" required>
      <input name="password" type="password" placeholder="Password" required>
      <button>Login</button>
    </form>
    <?php render_footer(); exit;
}

// UPLOAD form
if ($action === 'upload') {
    render_header("Upload - MyTube");
    if (!is_logged()) { echo "<div>Please <a href='index.php?action=login'>login</a> first.</div>"; render_footer(); exit; }
    if (!empty($error)) echo "<div style='color:red'>".h($error)."</div>";
    ?>
    <form method="post" action="index.php?action=upload" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input name="title" placeholder="Video title" required>
      <textarea name="description" placeholder="Description (optional)"></textarea>
      <label>Video file (mp4, webm, mov) - max 200MB</label>
      <input type="file" name="video" accept="video/*" required>
      <label>Thumbnail (jpg/png) - optional</label>
      <input type="file" name="thumb" accept="image/*">
      <button>Upload</button>
    </form>
    <?php render_footer(); exit;
}

// WATCH page
if ($action === 'watch' && isset($_GET['id'])) {
    $vid = (int)$_GET['id'];
    $stmt = $mysqli->prepare("SELECT v.*, u.username FROM videos v JOIN users u ON v.user_id=u.id WHERE v.id=? LIMIT 1");
    $stmt->bind_param("i",$vid); $stmt->execute(); $res = $stmt->get_result();
    if (!$row = $res->fetch_assoc()) { header("Location: index.php"); exit; }
    // increment views (simple)
    $mysqli->query("UPDATE videos SET views = views + 1 WHERE id = $vid");
    render_header(h($row['title']));
    $video_path = "uploads/".h($row['filename']);
    $thumb = $row['thumbnail'] ? "thumbs/".h($row['thumbnail']) : "";
    ?>
    <div class="video-player">
      <video class="thumb" controls poster="<?= $thumb ?>" style="width:100%;max-width:900px">
        <source src="<?= $video_path ?>" type="video/mp4">
        Your browser does not support the video tag.
      </video>
      <h2><?= h($row['title']) ?></h2>
      <div class="meta">By <a href="index.php?action=profile&id=<?= $row['user_id'] ?>"><?= h($row['username']) ?></a> • <?= (int)$row['views'] ?> views • <?= h($row['created_at']) ?></div>
      <p><?= nl2br(h($row['description'])) ?></p>

      <div class="actions" style="margin-top:8px;">
        <form method="post" action="index.php?action=like" style="display:inline">
          <input type="hidden" name="id" value="<?=$vid?>">
          <button type="submit">Like</button>
        </form>

        <?php if (is_logged() && current_user_id() == $row['user_id']): ?>
          <a href="index.php?action=editform&id=<?=$vid?>"><button>Edit</button></a>
          <form method="post" action="index.php?action=delete" onsubmit="return confirm('Delete video?');">
            <input type="hidden" name="id" value="<?=$vid?>">
            <input type="hidden" name="csrf" value="<?=csrf_token()?>">
            <button type="submit">Delete</button>
          </form>
        <?php endif; ?>
      </div>

      <!-- Comment form -->
      <hr>
      <h3>Comments</h3>
      <?php if (is_logged()): ?>
        <form method="post" action="index.php?action=comment">
          <input type="hidden" name="csrf" value="<?=csrf_token()?>">
          <input type="hidden" name="id" value="<?=$vid?>">
          <textarea name="comment" placeholder="Add a public comment..." required></textarea>
          <button>Comment</button>
        </form>
      <?php else: ?>
        <div>Please <a href="index.php?action=login">login</a> to comment.</div>
      <?php endif; ?>

      <?php
        $cstm = $mysqli->prepare("SELECT c.*, u.username FROM comments c JOIN users u ON c.user_id=u.id WHERE video_id=? ORDER BY c.created_at DESC LIMIT 100");
        $cstm->bind_param("i",$vid); $cstm->execute(); $cres = $cstm->get_result();
        while ($c = $cres->fetch_assoc()) {
            echo "<div style='padding:8px;border-bottom:1px solid #eee'><strong>".h($c['username'])."</strong> <span class='meta small'>".h($c['created_at'])."</span><div>".nl2br(h($c['comment']))."</div></div>";
        }
      ?>

      <hr>
      <h3>Suggested</h3>
      <div class="grid">
      <?php
        // Simple suggestions: other videos by same uploader, or top viewed
        $s = $mysqli->prepare("SELECT v.*, u.username FROM videos v JOIN users u ON v.user_id=u.id WHERE (v.user_id=? AND v.id!=?) OR v.id IN (SELECT id FROM videos ORDER BY views DESC LIMIT 4) LIMIT 6");
        $s->bind_param("ii",$row['user_id'],$vid); $s->execute(); $sres = $s->get_result();
        while ($r2 = $sres->fetch_assoc()) {
            $thumb2 = $r2['thumbnail'] ? "thumbs/".h($r2['thumbnail']) : "https://via.placeholder.com/320x180?text=VIDEO";
            echo "<div class='card'><a href='index.php?action=watch&id=".$r2['id']."'><img class='thumb' src='".$thumb2."'></a><div style='padding-top:8px'><strong>".h($r2['title'])."</strong><div class='meta small'>".h($r2['username'])."</div></div></div>";
        }
      ?>
      </div>

    </div>
    <?php render_footer(); exit;
}

// EDIT form
if ($action === 'editform' && isset($_GET['id'])) {
    $vid = (int)$_GET['id'];
    $stmt = $mysqli->prepare("SELECT * FROM videos WHERE id=? LIMIT 1");
    $stmt->bind_param("i",$vid); $stmt->execute(); $r = $stmt->get_result();
    if (!$row = $r->fetch_assoc()) { header("Location: index.php"); exit; }
    if (!is_logged() || current_user_id() != $row['user_id']) { echo "Not allowed"; exit; }
    render_header("Edit video");
    ?>
    <form method="post" action="index.php?action=edit&id=<?=$vid?>">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input name="title" value="<?=h($row['title'])?>" required>
      <textarea name="description"><?=h($row['description'])?></textarea>
      <button>Save</button>
    </form>
    <?php render_footer(); exit;
}

// PROFILE page
if ($action === 'profile' && isset($_GET['id'])) {
    $uid = (int)$_GET['id'];
    $u = user_by_id($mysqli, $uid);
    if (!$u) { header("Location: index.php"); exit; }
    render_header("Profile - " . h($u['username']));
    echo "<h2>".h($u['username'])."</h2>";
    // subscribe button
    if (is_logged() && current_user_id() != $uid) {
        // check subscription
        $stm = $mysqli->prepare("SELECT COUNT(*) as c FROM subscriptions WHERE subscriber_id=? AND channel_id=?");
        $sid = current_user_id();
        $stm->bind_param("ii",$sid,$uid); $stm->execute(); $rr = $stm->get_result(); $sub = $rr->fetch_assoc()['c']>0;
        if (!$sub) {
            echo '<form method="post" action="index.php?action=subscribe"><input type="hidden" name="channel_id" value="'.$uid.'"><button>Subscribe</button></form>';
        } else {
            echo "<div>Subscribed</div>";
        }
    }
    // list videos
    $stmt = $mysqli->prepare("SELECT * FROM videos WHERE user_id=? ORDER BY created_at DESC");
    $stmt->bind_param("i",$uid); $stmt->execute(); $res = $stmt->get_result();
    echo "<h3>Videos</h3><div class='grid'>";
    while ($v = $res->fetch_assoc()) {
        $thumb = $v['thumbnail'] ? "thumbs/".h($v['thumbnail']) : "https://via.placeholder.com/320x180?text=VIDEO";
        echo "<div class='card'><a href='index.php?action=watch&id=".$v['id']."'><img class='thumb' src='".$thumb."'></a><div style='padding-top:8px'><strong>".h($v['title'])."</strong><div class='meta small'>".(int)$v['views']." views</div></div></div>";
    }
    echo "</div>";
    render_footer(); exit;
}

// Default fallback
header("Location: index.php");
exit;
