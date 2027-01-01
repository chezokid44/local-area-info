<?php
declare(strict_types=1);

namespace App;

/**
 * The picture gallery, and pictures for news stories.
 * Files are kept in app/storage/photos, outside the public folder, and sent by file() below,
 * so a picture that is waiting or turned down can't be opened by guessing its address.
 */
final class Photos
{
    private const PAGE = 24;
    private const FULL = 1600;
    private const THUMB = 480;

    public static function folder(): string
    {
        return (getenv('APP_PHOTOS') ?: __DIR__ . '/../storage/photos') . '/';
    }

    public static function latest(int $limit): array
    {
        return Db::all("SELECT id, title, width, height FROM photos WHERE kind = 'gallery' AND status = 'approved' ORDER BY id DESC LIMIT $limit");
    }

    public static function index(): array
    {
        $where = "kind = 'gallery' AND status = 'approved'";
        $params = [];
        if (in_array($village = Request::query('village'), ['cheslyn_hay', 'great_wyrley'], true)) {
            $where .= " AND village IN ('both', ?)";
            $params[] = $village;
        }
        if (Request::query('age') === 'old') {
            $where .= ' AND year < ?';
            $params[] = (int) date('Y') - 20;
        }
        $page = Request::page();
        $total = (int) Db::value("SELECT COUNT(*) FROM photos WHERE $where", $params);
        return [
            'photos' => Db::all("SELECT id, title, year, width, height FROM photos WHERE $where ORDER BY id DESC LIMIT " . self::PAGE . ' OFFSET ' . ($page - 1) * self::PAGE, $params),
            'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PAGE)),
        ];
    }

    /** One photo, if this visitor may see it. */
    private static function find(int $id): array
    {
        $photo = Db::row('SELECT p.*, u.username FROM photos p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ?', [$id]);
        if (!$photo || ($photo['status'] !== 'approved' && !self::canEdit($photo, Auth::user()))) {
            throw new ApiError(404, 'We can\'t find that photo.');
        }
        return $photo;
    }

    /** Everything one member has shared. Pictures on news stories stay. */
    public static function removeAllBy(int $userId): void
    {
        foreach (Db::all("SELECT id FROM photos WHERE user_id = ? AND kind = 'gallery'", [$userId]) as $photo) {
            self::remove($photo['id']);
        }
    }

    private static function canEdit(array $photo, ?array $user): bool
    {
        return $user && (Auth::isStaff($user) || $photo['user_id'] === $user['id']);
    }

    public static function item(): array
    {
        $photo = self::find((int) Request::query('id'));
        $canEdit = self::canEdit($photo, Auth::user());
        $near = fn (string $sql): ?int => ($id = Db::value("SELECT id FROM photos WHERE kind = 'gallery' AND status = 'approved' AND id $sql LIMIT 1", [$photo['id']])) ? (int) $id : null;
        unset($photo['user_id'], $photo['file']);
        return ['item' => $photo, 'can_edit' => $canEdit, 'newer' => $near('> ? ORDER BY id'), 'older' => $near('< ? ORDER BY id DESC')];
    }

    public static function mine(): array
    {
        return ['photos' => Db::all("SELECT id, title, status FROM photos WHERE user_id = ? AND kind = 'gallery' ORDER BY id DESC LIMIT 100", [Auth::require()['id']])];
    }

    /** Send the picture itself. */
    public static function file(): never
    {
        $photo = self::find((int) Request::query('id'));
        $path = self::folder() . $photo['file'] . (Request::query('size') === 'small' ? '-small' : '') . '.jpg';
        if (!is_file($path)) {
            throw new ApiError(404, 'We can\'t find that photo.');
        }
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: ' . ($photo['status'] === 'approved' ? 'private, max-age=3600' : 'private, no-store'));
        readfile($path);
        exit;
    }

    /**
     * Check and store an uploaded picture, and return its name and size. Every picture is drawn
     * again from scratch, which drops hidden details such as where a phone took it, and anything
     * harmful tucked inside the file.
     */
    private static function store(string $field): array
    {
        $data = Request::text($field, 12_000_000);
        $raw = base64_decode(preg_replace('~^data:image/[a-z]+;base64,~', '', $data), true);
        $info = $raw ? @getimagesizefromstring($raw) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new ApiError(422, 'Choose a JPEG, PNG or WebP picture.', $field);
        }
        [$width, $height] = $info;
        if ($width < 200 || $height < 200 || $width * $height > 12_000_000) {
            throw new ApiError(422, $width * $height > 12_000_000 ? 'That picture is too large.' : 'That picture is too small.', $field);
        }
        $image = @imagecreatefromstring($raw);
        if (!$image) {
            throw new ApiError(422, 'We can\'t read that picture. It may be damaged.', $field);
        }
        $folder = self::folder();
        if (!is_dir($folder) && !mkdir($folder, 0700, true)) {
            throw new \RuntimeException('Cannot create the photos folder.');
        }
        $name = bin2hex(random_bytes(16));
        $size = self::write($image, self::FULL, "$folder$name.jpg");
        self::write($image, self::THUMB, "$folder$name-small.jpg");
        return ['file' => $name, 'width' => $size[0], 'height' => $size[1]];
    }

    private static function write(\GdImage $image, int $max, string $path): array
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, $max / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $new = imagecreatetruecolor($nw, $nh);
        imagefill($new, 0, 0, imagecolorallocate($new, 255, 255, 255));
        imagecopyresampled($new, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imageinterlace($new, true);
        if (!imagejpeg($new, $path, 84)) {
            throw new \RuntimeException('Cannot save a photo. Check the space left and the permissions of app/storage.');
        }
        return [$nw, $nh];
    }

    private static function insert(array $user, string $kind, array $stored, string $title, string $description, string $village, ?int $year, string $status): int
    {
        Db::run('INSERT INTO photos (kind, user_id, title, description, village, year, file, width, height, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$kind, $user['id'], $title, $description, $village, $year, $stored['file'], $stored['width'], $stored['height'], $status, db_time()]);
        return (int) Db::pdo()->lastInsertId();
    }

    /** Add a photo, or change the words on one. */
    public static function save(): array
    {
        $user = Auth::require();
        $staff = Auth::isStaff($user);
        $id = Request::int('id');
        $old = $id ? self::find($id) : null;
        if ($old && !self::canEdit($old, $user)) {
            throw new ApiError(403, 'You can only change your own photos.');
        }
        $title = Request::required('title', 120);
        $description = Request::text('description', 1000);
        $village = Places::village(Request::text('village'));
        $year = Request::text('year');
        if ($year !== '' && (!ctype_digit($year) || (int) $year < 1840 || (int) $year > (int) date('Y'))) {
            throw new ApiError(422, 'Enter a year such as 1985, or leave this empty.', 'year');
        }
        $year = $year === '' ? null : (int) $year;
        WordFilter::check(['title' => $title, 'description' => $description]);
        if ($old) {
            // Staff saving a photo that was turned down brings it back.
            $status = $staff && $old['status'] === 'rejected' ? 'approved' : $old['status'];
            Db::run('UPDATE photos SET title = ?, description = ?, village = ?, year = ?, status = ? WHERE id = ?', [$title, $description, $village, $year, $status, $id]);
            $staff && Admin::log($user, 'photo', $title);
            return ['id' => $id, 'message' => 'Saved.'];
        }
        if (!Request::bool('permission')) {
            throw new ApiError(422, 'Please confirm you are allowed to share this photo.', 'permission');
        }
        $staff || RateLimit::checkAndHit('photo', (string) $user['id'], 20, 3600);
        $status = $staff ? 'approved' : 'pending';
        $id = self::insert($user, 'gallery', self::store('image'), $title, $description, $village, $year, $status);
        return ['id' => $id, 'message' => $staff ? 'Your photo is in the gallery.' : 'Thank you. Your photo will appear once it has been approved.'];
    }

    /** Store a picture for a news story and return its id. */
    public static function forNews(array $user, string $alt): int
    {
        return self::insert($user, 'news', self::store('image'), $alt, '', 'both', null, 'approved');
    }

    public static function remove(int $id): void
    {
        $file = Db::value('SELECT file FROM photos WHERE id = ?', [$id]);
        if ($file) {
            Db::run('DELETE FROM photos WHERE id = ?', [$id]);
            foreach (['', '-small'] as $end) {
                @unlink(self::folder() . "$file$end.jpg");
            }
        }
    }

    public static function delete(): array
    {
        $user = Auth::require();
        $photo = self::find(Request::int('id'));
        if (!self::canEdit($photo, $user)) {
            throw new ApiError(403, 'You can only delete your own photos.');
        }
        self::remove($photo['id']);
        Auth::isStaff($user) && Admin::log($user, 'delete', "photo {$photo['title']}");
        return ['message' => 'Photo deleted.'];
    }
}
