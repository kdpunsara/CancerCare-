<?php
session_start();
require_once __DIR__ . '/../../../config/database.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'doctor') {
    header("Location: ../../../index.php");
    exit();
}

// ---- Fetch all active motivation resources (newest first) ----
$resources = $conn->query("SELECT resource_id, title, content_type, content_url, description, category, published_date
                           FROM motivationresource
                           WHERE is_active = 1
                           ORDER BY published_date DESC, resource_id DESC")->fetch_all(MYSQLI_ASSOC);

// Small icon map for content types
function contentTypeIcon($type) {
    switch (strtolower($type)) {
        case 'video':   return '🎬';
        case 'pdf':     return '📑';
        case 'article': return '📄';
        case 'audio':   return '🎧';
        case 'link':    return '🔗';
        default:        return '💬'; // message
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Motivation & Patient Support - CancerCare</title>
<link rel="stylesheet" href="../../../public/css/base.css">
<style>
/* Category badges */
.theme-badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 10px; }
.theme-mental-health { background: #f3e8ff; color: #7c3aed; }
.theme-nutrition { background: #e5f6e9; color: #059669; }
.theme-recovery-stories { background: #e2f7f3; color: #0d9488; }
.theme-treatment-support { background: #e8edfe; color: #3b55d9; }
.theme-family-support { background: #fdf1de; color: #d97706; }
.theme-general-motivation { background: #eef1f6; color: #101a33; }
/* Resource cards (whole card is a link) */
.motivation-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; padding: 20px; }
.motivation-card { display: flex; flex-direction: column; background: var(--bg); border: 1px solid var(--border); border-radius: var(--radius-md); padding: 20px; text-decoration: none; color: inherit; transition: all 0.2s ease; }
.motivation-card:hover { border-color: var(--blue); box-shadow: 0 4px 12px rgba(79, 110, 247, 0.10); transform: translateY(-2px); }
.motivation-card h4 { font-size: 15px; font-weight: 700; margin: 0 0 10px; color: var(--text); }
.motivation-card p { font-size: 13.5px; color: var(--text-muted); line-height: 1.6; margin: 0 0 14px; flex-grow: 1; }
.motivation-card .meta { font-size: 12px; color: var(--text-faint); font-weight: 600; display: flex; align-items: center; gap: 6px; }
.motivation-card .open-hint { color: var(--blue); }
@media (max-width: 1024px) { .motivation-grid { grid-template-columns: repeat(2, 1fr); } }
@media (max-width: 640px) { .motivation-grid { grid-template-columns: 1fr; } }
</style>
</head>
<body>
<div class="app">
    <?php $current_page = 'motivation'; require_once __DIR__ . '/../../../includes/doctor_sidebar.php'; ?>

    <main class="main">
        <header class="topbar">
            <div class="topbar-left">
                <div>
                    <h2>Motivation &amp; Patient Support</h2>
                    <p class="date">Publish and share motivational content for patients and families.</p>
                </div>
            </div>
            <div class="topbar-actions">
                <a href="../../../index.php?logout=1" class="signout-btn">Sign Out</a>
            </div>
        </header>

        <section class="content">

            <?php if (isset($_GET['msg']) && $_GET['msg'] === 'added'): ?>
                <div class="card panel" style="border-left: 4px solid var(--teal); margin-bottom: 20px;">
                    <p class="panel-note" style="color: var(--teal);">Motivational content published successfully.</p>
                </div>
            <?php endif; ?>
            <?php if (isset($_GET['error'])): ?>
                <div class="card panel" style="border-left: 4px solid var(--red); margin-bottom: 20px;">
                    <p class="panel-note" style="color: var(--red);">
                        <?php echo $_GET['error'] === 'invalid_resource' ? 'Could not publish: title, category, link and description are all required.' : 'Database error while publishing. Please try again.'; ?>
                    </p>
                </div>
            <?php endif; ?>

            <!-- Add Motivational Content -->
            <div class="card form-card">
                <h3 class="form-title">Add Motivational Content</h3>
                <p class="form-subtitle">Publish a new resource to the library below. Patients and doctors open it through the link you provide.</p>

                <form method="POST" action="../doctor_actions.php">
                    <input type="hidden" name="action" value="add_motivation_resource">

                    <div class="form-grid">
                        <div class="form-field">
                            <label>Title <span style="color: var(--red);">*</span></label>
                            <input type="text" name="title" required placeholder="e.g. One question at a time">
                        </div>
                        <div class="form-field">
                            <label>Category <span style="color: var(--red);">*</span></label>
                            <select name="category" required>
                                <option value="">-- Select Category --</option>
                                <option value="Mental Health">Mental Health</option>
                                <option value="Nutrition">Nutrition</option>
                                <option value="Recovery Stories">Recovery Stories</option>
                                <option value="Treatment Support">Treatment Support</option>
                                <option value="Family Support">Family Support</option>
                                <option value="General Motivation">General Motivation</option>
                            </select>
                        </div>
                        <div class="form-field">
                            <label>Content Type <span style="color: var(--red);">*</span></label>
                            <select name="content_type" required>
                                <option value="Article">Article</option>
                                <option value="Video">Video</option>
                                <option value="PDF">PDF</option>
                                <option value="Audio">Audio</option>
                                <option value="Message">Message</option>
                                <option value="Link">Link</option>
                            </select>
                        </div>
                        <div class="form-field">
                            <label>Content URL (opens on click) <span style="color: var(--red);">*</span></label>
                            <input type="text" name="content_url" required placeholder="https://... or /uploads/... file path">
                        </div>
                        <div class="form-field form-field-wide">
                            <label>Description <span style="color: var(--red);">*</span></label>
                            <textarea name="description" rows="3" required placeholder="A short summary shown on the card..."></textarea>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-primary">Publish Content</button>
                    </div>
                </form>
            </div>

            <!-- Motivation Library -->
            <div class="card list-card wide-card">
                <div class="list-card-header" style="flex-direction: column; align-items: flex-start; gap: 4px;">
                    <h3>Motivation Library (<?php echo count($resources); ?> resources)</h3>
                    <p class="table-caption" style="margin: 0;">Click any card to open the full content in a new tab.</p>
                </div>

                <div class="motivation-grid">
                    <?php if (empty($resources)): ?>
                        <p style="grid-column: 1 / -1; text-align: center; padding: 30px; color: var(--text-muted); margin: 0;">
                            No motivational content published yet. Use the form above to add the first resource.
                        </p>
                    <?php else: ?>
                        <?php foreach ($resources as $r):
                            $badge_class = 'theme-' . str_replace(' ', '-', strtolower($r['category']));
                            $url = !empty($r['content_url']) ? $r['content_url'] : '#';
                        ?>
                            <a class="motivation-card" href="<?php echo htmlspecialchars($url); ?>" target="_blank" rel="noopener">
                                <span class="theme-badge <?php echo htmlspecialchars($badge_class); ?>"><?php echo htmlspecialchars($r['category']); ?></span>
                                <h4><?php echo htmlspecialchars($r['title']); ?></h4>
                                <p><?php echo htmlspecialchars($r['description']); ?></p>
                                <span class="meta">
                                    <?php echo contentTypeIcon($r['content_type']); ?> <?php echo htmlspecialchars($r['content_type']); ?>
                                    &middot; <?php echo date('M d, Y', strtotime($r['published_date'])); ?>
                                    &middot; <span class="open-hint">Open ↗</span>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

        </section>
    </main>
</div>
</body>
</html>