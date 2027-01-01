<?php
declare(strict_types=1);

namespace App;

/** The business directory: listings, claims, and a history of edits. */
final class Businesses
{
    private const PAGE = 24;
    public const CATEGORIES = ['Food and drink', 'Shops', 'Trades and home', 'Garages and motoring', 'Health and beauty', 'Sport and fitness',
        'Children and education', 'Pets and animals', 'Professional services', 'Property', 'Events and leisure', 'Clubs and community', 'Other'];
    /** The parts of a listing an owner can change, and that undo puts back. */
    private const FIELDS = ['name', 'category', 'description', 'address', 'town', 'postcode', 'miles', 'phone', 'email', 'website', 'hours'];

    public static function radius(): int
    {
        return max(1, (int) Settings::get('radius_miles') ?: 10);
    }

    /** What the search and edit forms need to fill their lists. */
    public static function options(): array
    {
        return ['categories' => self::CATEGORIES, 'towns' => Places::TOWNS, 'radius' => self::radius()];
    }

    public static function index(): array
    {
        $where = ["status = 'approved'"];
        $params = [];
        if (($q = Request::query('q')) !== '') {
            $where[] = '(name LIKE ? OR description LIKE ? OR category LIKE ?)';
            array_push($params, Db::like($q), Db::like($q), Db::like($q));
        }
        foreach (['category', 'town'] as $name) {
            if (($value = Request::query($name)) !== '') {
                $where[] = "$name = ?";
                $params[] = $value;
            }
        }
        if (($miles = (int) Request::query('miles')) > 0) {
            $where[] = 'miles <= ?';
            $params[] = $miles;
        }
        $where = implode(' AND ', $where);
        $page = Request::page();
        $total = (int) Db::value("SELECT COUNT(*) FROM businesses WHERE $where", $params);
        return [
            'businesses' => Db::all("SELECT id, name, category, LEFT(description, 160) AS description, town, miles, phone FROM businesses WHERE $where
                ORDER BY town IN ('Cheslyn Hay', 'Great Wyrley') DESC, miles, name LIMIT " . self::PAGE . ' OFFSET ' . ($page - 1) * self::PAGE, $params),
            'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PAGE)),
        ];
    }

    private static function find(int $id): array
    {
        return Db::row('SELECT * FROM businesses WHERE id = ?', [$id]) ?? throw new ApiError(404, 'We can\'t find that business.');
    }

    private static function canEdit(array $business, ?array $user): bool
    {
        return $user && (Auth::isStaff($user) || $business['owner_id'] === $user['id']);
    }

    public static function item(): array
    {
        $user = Auth::user();
        $business = self::find((int) Request::query('id'));
        $canEdit = self::canEdit($business, $user);
        if ($business['status'] !== 'approved' && !$canEdit) {
            throw new ApiError(404, 'We can\'t find that business.');
        }
        $claim = $user ? Db::row("SELECT id FROM business_claims WHERE business_id = ? AND user_id = ? AND status = 'pending'", [$business['id'], $user['id']]) : null;
        if ($business['address'] === '' && !$canEdit) {
            // No address usually means someone's home, so only show the area, such as WS6.
            $business['postcode'] = explode(' ', $business['postcode'])[0];
        }
        $claimed = $business['owner_id'] !== null;
        unset($business['owner_id']);
        return ['item' => $business + ['claimed' => $claimed], 'can_edit' => $canEdit, 'claim_waiting' => $claim !== null];
    }

    public static function mine(): array
    {
        $user = Auth::require();
        return [
            'businesses' => Db::all('SELECT id, name, town, status FROM businesses WHERE owner_id = ? ORDER BY name LIMIT 100', [$user['id']]),
            'claims' => Db::all("SELECT b.id, b.name, c.status FROM business_claims c JOIN businesses b ON b.id = c.business_id
                WHERE c.user_id = ? AND c.status <> 'approved' ORDER BY c.id DESC LIMIT 20", [$user['id']]),
        ];
    }

    public static function save(): array
    {
        $user = Auth::require();
        $staff = Auth::isStaff($user);
        $id = Request::int('id');
        $old = $id ? self::find($id) : null;
        if ($old && !self::canEdit($old, $user)) {
            throw new ApiError(403, 'You can only change your own listings.');
        }
        $new = [
            'name' => Request::required('name', 100),
            'category' => Request::text('category'),
            'description' => Request::required('description', 3000),
            'address' => Request::text('address', 190),
            'town' => Request::text('town'),
            'postcode' => Places::postcode(Request::text('postcode', 20)),
            'miles' => 0,
            'phone' => Request::text('phone', 30),
            'email' => mb_strtolower(Request::text('email', 190)),
            'website' => Request::text('website', 190),
            'hours' => Request::text('hours', 500),
        ];
        if (!in_array($new['category'], self::CATEGORIES, true)) {
            throw new ApiError(422, 'Choose a category.', 'category');
        }
        if (!in_array($new['town'], Places::TOWNS, true)) {
            throw new ApiError(422, 'Choose the nearest town or village.', 'town');
        }
        if ($new['phone'] !== '' && !preg_match('/^\+?[\d ()-]{8,30}$/', $new['phone'])) {
            throw new ApiError(422, 'Enter a phone number, using digits and spaces.', 'phone');
        }
        if ($new['email'] !== '' && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) {
            throw new ApiError(422, 'Enter a valid email address.', 'email');
        }
        if ($new['website'] !== '') {
            $new['website'] = preg_match('~^https?://~i', $new['website']) ? $new['website'] : 'https://' . $new['website'];
            if (!filter_var($new['website'], FILTER_VALIDATE_URL) || !str_contains((string) parse_url($new['website'], PHP_URL_HOST), '.')) {
                throw new ApiError(422, 'Enter a web address, such as www.example.co.uk.', 'website');
            }
        }
        WordFilter::check(array_intersect_key($new, array_flip(['name', 'description', 'address', 'website', 'hours'])));

        $old || $staff || RateLimit::check('submit', (string) $user['id'], 20, 3600);
        RateLimit::checkAndHit('postcode', (string) $user['id'], 60, 3600);
        $miles = Places::miles($new['postcode']);
        $new['miles'] = number_format($miles, 1, '.', '');
        $moved = !$old || $old['postcode'] !== $new['postcode'];
        if ($moved && $miles > self::radius() && !($staff && Request::bool('allow_outside'))) {
            throw new ApiError(422, "That postcode is {$new['miles']} miles away. The directory covers businesses within " . self::radius() . ' miles.', 'postcode');
        }

        if ($old) {
            $before = array_intersect_key($old, array_flip(self::FIELDS));
            if (array_map('strval', $before) == array_map('strval', $new)) {
                return ['id' => $id, 'message' => 'Nothing was changed.'];
            }
            // An edit to a rejected listing sends it back for another look.
            $status = $old['status'] === 'rejected' ? ($staff ? 'approved' : 'pending') : $old['status'];
            Db::transaction(function () use ($id, $user, $before, $new, $status): void {
                self::remember($id, $user, $before);
                self::write($id, $new, $status);
            });
        } else {
            $status = $staff ? 'approved' : 'pending';
            // Staff add listings for others to claim; anyone else is adding their own.
            $owner = $staff && !Request::bool('mine') ? null : $user['id'];
            $staff || RateLimit::hit('submit', (string) $user['id']);
            Db::run('INSERT INTO businesses (' . implode(', ', self::FIELDS) . ', status, owner_id, created_at, updated_at) VALUES (' . implode(', ', array_fill(0, count(self::FIELDS) + 4, '?')) . ')',
                [...array_values($new), $status, $owner, db_time(), db_time()]);
            $id = (int) Db::pdo()->lastInsertId();
        }
        $staff && Admin::log($user, 'business', $new['name']);
        return ['id' => $id, 'message' => $status === 'approved' ? 'Saved. The listing is up to date.' : 'Thank you. The listing will appear once it has been approved.'];
    }

    private static function write(int $id, array $fields, string $status): void
    {
        Db::run('UPDATE businesses SET ' . implode(' = ?, ', self::FIELDS) . ' = ?, status = ?, updated_at = ? WHERE id = ?',
            [...array_map(fn (string $f): mixed => $fields[$f], self::FIELDS), $status, db_time(), $id]);
    }

    private static function remember(int $id, array $user, array $before): void
    {
        Db::run('INSERT INTO business_changes (business_id, user_id, before_json, created_at) VALUES (?, ?, ?, ?)',
            [$id, $user['id'], json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), db_time()]);
    }

    /** What changed in each edit, newest first. */
    public static function history(): array
    {
        Auth::require('moderator');
        $business = self::find((int) Request::query('id'));
        $after = array_intersect_key($business, array_flip(self::FIELDS));
        $changes = [];
        foreach (Db::all('SELECT c.id, c.before_json, c.created_at, u.username FROM business_changes c LEFT JOIN users u ON u.id = c.user_id
            WHERE c.business_id = ? ORDER BY c.id DESC LIMIT 50', [$business['id']]) as $row) {
            $before = json_decode($row['before_json'], true);
            $fields = [];
            foreach ($before as $name => $value) {
                if ((string) $value !== (string) $after[$name] && $name !== 'miles') {
                    $fields[] = ['field' => $name, 'before' => (string) $value, 'after' => (string) $after[$name]];
                }
            }
            $changes[] = ['id' => $row['id'], 'username' => $row['username'], 'created_at' => $row['created_at'], 'fields' => $fields];
            $after = $before;
        }
        $owner = $business['owner_id'] ? Db::value('SELECT username FROM users WHERE id = ?', [$business['owner_id']]) : null;
        return ['owner' => $owner, 'changes' => $changes];
    }

    /** Put a listing back to how it was before an edit. */
    public static function undo(): array
    {
        $user = Auth::require('moderator');
        $change = Db::row('SELECT * FROM business_changes WHERE id = ?', [Request::int('id')]) ?? throw new ApiError(404, 'We can\'t find that change.');
        $business = self::find($change['business_id']);
        Db::transaction(function () use ($business, $user, $change): void {
            self::remember($business['id'], $user, array_intersect_key($business, array_flip(self::FIELDS)));
            self::write($business['id'], json_decode($change['before_json'], true), $business['status']);
        });
        Admin::log($user, 'undo', $business['name']);
        return ['message' => 'The listing is back to how it was before that edit.'];
    }

    public static function claim(): array
    {
        $user = Auth::require();
        $business = self::find(Request::int('id'));
        $proof = Request::required('proof', 1000);
        if ($business['status'] !== 'approved') {
            throw new ApiError(404, 'We can\'t find that business.');
        }
        if ($business['owner_id'] !== null) {
            throw new ApiError(422, 'Someone already looks after this listing. Contact us if that is wrong.');
        }
        if (Db::value("SELECT COUNT(*) FROM business_claims WHERE business_id = ? AND user_id = ? AND status = 'pending'", [$business['id'], $user['id']])) {
            throw new ApiError(422, 'We already have your claim and will look at it soon.');
        }
        RateLimit::checkAndHit('submit', (string) $user['id'], 20, 3600);
        Db::run('INSERT INTO business_claims (business_id, user_id, proof, created_at) VALUES (?, ?, ?, ?)', [$business['id'], $user['id'], $proof, db_time()]);
        return ['message' => 'Thank you. We will check your claim and email you.'];
    }

    /** Take the owner off a listing, so it can be claimed again. */
    public static function release(): array
    {
        $user = Auth::require('moderator');
        $business = self::find(Request::int('id'));
        Db::run('UPDATE businesses SET owner_id = NULL WHERE id = ?', [$business['id']]);
        Admin::log($user, 'release', $business['name']);
        return ['message' => 'The owner has been removed. The listing can be claimed again.'];
    }

    public static function delete(): array
    {
        $user = Auth::require();
        $business = self::find(Request::int('id'));
        if (!self::canEdit($business, $user)) {
            throw new ApiError(403, 'You can only delete your own listings.');
        }
        Db::run('DELETE FROM businesses WHERE id = ?', [$business['id']]);
        Auth::isStaff($user) && Admin::log($user, 'delete', "business {$business['name']}");
        return ['message' => 'Listing deleted.'];
    }
}
