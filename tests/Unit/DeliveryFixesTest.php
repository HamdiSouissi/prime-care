<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Services\IntakeService;
use PDO;
use Throwable;

/**
 * Non-régression des défauts corrigés avant la remise de l'application au client.
 */
final class DeliveryFixesTest
{
    public static function run(callable $assert): void
    {
        self::asNeededLimits($assert);
        self::glycemiaContext($assert);
        self::patientNaming($assert);
        self::thresholdSettings($assert);
        self::prescriptionMaximum($assert);
        self::installer($assert);
        self::patientCivility($assert);
    }

    private static function asNeededLimits(callable $assert): void
    {
        $pdo = Database::connection();
        $rxId = (int) $pdo->query('SELECT id FROM prescriptions WHERE as_needed = 1 AND deleted_at IS NULL LIMIT 1')->fetchColumn();
        $pdo->exec("UPDATE prescriptions SET min_interval_h = 2, max_per_day = 2 WHERE id = {$rxId}");

        // Jour fixe loin dans le futur : aucune prise de démonstration dans la fenêtre des 24 h
        $first = IntakeService::giveAsNeeded($rxId, 3, ['client_uuid' => 'fix-uuid-1'], '2040-03-10 06:00:00');
        $second = IntakeService::giveAsNeeded($rxId, 3, [], '2040-03-10 09:00:00');
        $third = IntakeService::giveAsNeeded($rxId, 3, [], '2040-03-10 12:00:00');
        $assert($first['ok'] && $second['ok'], 'Si besoin: les deux premières prises dans la limite sont acceptées');
        $assert(
            $third['ok'] === false && $third['http_status'] === 422 && ($third['code'] ?? '') === 'MAX_PER_DAY_REACHED',
            'Si besoin: la 3e prise en 24 h est refusée quand le maximum est de 2'
        );

        $replay = IntakeService::giveAsNeeded($rxId, 3, ['client_uuid' => 'fix-uuid-1'], '2040-03-10 06:00:00');
        $assert($replay['ok'] === true && $replay['http_status'] === 200, 'Si besoin: le rejeu hors ligne d’une prise déjà enregistrée reste accepté');

        $later = IntakeService::giveAsNeeded($rxId, 3, [], '2040-03-11 06:30:00');
        $assert($later['ok'] === true, 'Si besoin: une prise redevient possible quand la première sort de la fenêtre de 24 h');
    }

    private static function glycemiaContext(callable $assert): void
    {
        $expected = [3 => 'bedtime', 8 => 'fasting', 10 => 'post_meal', 12 => 'pre_meal', 14 => 'post_meal',
            16 => 'routine', 19 => 'pre_meal', 20 => 'post_meal', 23 => 'bedtime'];
        $wrong = [];
        foreach ($expected as $hour => $context) {
            if (!function_exists('glycemia_context_for_hour') || glycemia_context_for_hour($hour) !== $context) {
                $wrong[] = $hour . 'h';
            }
        }
        $assert($wrong === [], 'Glycémie: contexte pré-sélectionné cohérent avec l’heure (écarts : ' . implode(', ', $wrong) . ')');
    }

    private static function patientNaming(callable $assert): void
    {
        $pdo = Database::connection();
        $original = $pdo->query('SELECT * FROM patients WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $pdo->prepare('UPDATE patients SET first_name = ?, last_name = ?, gender = ?, birth_date = ?, address = ?, hypo_protocol = ? WHERE id = 1')
            ->execute(['Jeanne', 'Martin', 'F', '1939-02-03', '8 rue des Lilas, 69003 Lyon', "Protocole témoin <Lyon>\nDeux sucres."]);

        // Seuil réglé depuis « Mesures & Seuils » : c’est lui qui déclenche l’alerte, il doit être affiché
        $pdo->exec("UPDATE measure_types SET crit_low = 0.80 WHERE code = 'glycemia'");

        $router = self::router();
        $admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        Auth::loginUser($admin, false, 'password');

        $html = [];
        $docId = (int) $pdo->query("SELECT id FROM documents WHERE deleted_at IS NULL AND mime = 'application/pdf' LIMIT 1")->fetchColumn();
        foreach (['/', '/today', '/more', '/documents', '/documents/' . $docId, '/settings', '/settings/attendance/qr-print'] as $path) {
            $html[$path] = self::get($router, $path)->body();
        }

        $leaks = [];
        foreach ($html as $path => $body) {
            if (preg_match('/M\. (Henri )?Benali|Henri BENALI|14 avenue de la République/u', $body) === 1) {
                $leaks[] = $path;
            }
        }
        $assert($leaks === [], 'Nom du patient: aucune trace du patient de démonstration (' . implode(', ', $leaks) . ')');
        $assert(str_contains($html['/documents'], 'Mme Jeanne Martin'), 'Nom du patient: le dossier de documents affiche Mme Jeanne Martin');
        $assert(str_contains($html['/settings/attendance/qr-print'], '8 rue des Lilas'), 'Affiche QR: adresse issue de la fiche patient');
        $assert(
            str_contains($html['/today'], 'Protocole témoin &lt;Lyon&gt;'),
            'Hypoglycémie: la saisie affiche le protocole enregistré pour le patient (échappé)'
        );

        // Le contexte de saisie est mémorisé par processus : à vérifier ici, au premier rendu
        $assert(
            str_contains($html['/today'], 'URGENCE HYPOGLYCÉMIE (&lt; 0,80 g/L)'),
            'Hypoglycémie: le seuil affiché est celui qui déclenche l’alerte'
        );
        $pdo->exec("UPDATE measure_types SET crit_low = 0.70 WHERE code = 'glycemia'");

        $restore = $pdo->prepare('UPDATE patients SET first_name = ?, last_name = ?, gender = ?, birth_date = ?, address = ?, hypo_protocol = ? WHERE id = 1');
        $restore->execute([$original['first_name'], $original['last_name'], $original['gender'], $original['birth_date'], $original['address'], $original['hypo_protocol']]);
        Auth::logout();
    }

    private static function thresholdSettings(callable $assert): void
    {
        $pdo = Database::connection();
        $router = self::router();
        $admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        Auth::loginUser($admin, false, 'password');

        $res = self::post($router, '/settings/thresholds', [
            'threshold_hypo' => '0,75', 'target_glycemia_fasting_min' => '0,85', 'target_glycemia_fasting_max' => '1,25',
            'target_glycemia_postprandial_max' => '1,70', 'threshold_hyper' => '2,40',
        ]);
        $p = $pdo->query('SELECT * FROM patients WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $mt = $pdo->query("SELECT * FROM measure_types WHERE patient_id = 1 AND code = 'glycemia'")->fetch(PDO::FETCH_ASSOC);

        $assert($res->status() < 400, 'Réglages: l’enregistrement des seuils ne plante pas (HTTP ' . $res->status() . ')');
        $assert(
            (float) $p['hypo_threshold_g_l'] === 0.75 && (float) $p['hyper_threshold_g_l'] === 2.40 && (float) $p['target_glycemia_postmeal_max'] === 1.70,
            'Réglages: les seuils sont enregistrés sur la fiche patient'
        );
        $assert(
            (float) $mt['crit_low'] === 0.75 && (float) $mt['low'] === 0.85 && (float) $mt['high'] === 1.70 && (float) $mt['crit_high'] === 2.40,
            'Réglages: les mêmes seuils pilotent l’évaluation des glycémies saisies'
        );

        self::post($router, '/settings/thresholds', [
            'threshold_hypo' => '0,70', 'target_glycemia_fasting_min' => '0,80', 'target_glycemia_fasting_max' => '1,30',
            'target_glycemia_postprandial_max' => '1,80', 'threshold_hyper' => '2,50',
        ]);
        Auth::logout();
    }

    private static function prescriptionMaximum(callable $assert): void
    {
        $pdo = Database::connection();
        $router = self::router();
        $admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        Auth::loginUser($admin, false, 'password');

        $medId = (int) $pdo->query('SELECT id FROM medications LIMIT 1')->fetchColumn();
        self::post($router, '/admin/prescriptions', [
            'medication_id' => $medId, 'dose' => '1', 'unit' => 'comprimé', 'start_date' => date('Y-m-d'),
            'as_needed' => '1', 'min_interval_h' => '8', 'max_per_day' => '2', 'scheduled_times' => '',
        ]);
        $row = $pdo->query('SELECT * FROM prescriptions ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $assert(
            (int) $row['min_interval_h'] === 8 && (int) $row['max_per_day'] === 2,
            'Plan de traitement: intervalle et maximum par 24 h saisis sont enregistrés'
        );
        self::post($router, '/admin/prescriptions/' . (int) $row['id'] . '/update', [
            'dose' => '1', 'unit' => 'comprimé', 'is_active' => '1', 'min_interval_h' => '4', 'max_per_day' => '3',
        ]);
        $row = $pdo->query('SELECT * FROM prescriptions WHERE id = ' . (int) $row['id'])->fetch(PDO::FETCH_ASSOC);
        $assert(
            (int) $row['min_interval_h'] === 4 && (int) $row['max_per_day'] === 3,
            'Plan de traitement: les limites d’un « si besoin » existant sont modifiables'
        );
        $pdo->exec('UPDATE prescriptions SET is_active = 0 WHERE id = ' . (int) $row['id']);
        Auth::logout();
    }

    private static function installer(callable $assert): void
    {
        $root = dirname(__DIR__, 2);
        $db = 'prime_care_setup_test';
        $server = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', Config::get('db.host'), Config::get('db.port')),
            (string) Config::get('db.user'),
            (string) Config::get('db.pass'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $server->exec("DROP DATABASE IF EXISTS `{$db}`");

        $ini = tempnam(sys_get_temp_dir(), 'pcini');
        $cfg = $ini . '.config.php';
        file_put_contents($ini, sprintf(
            "[database]\nhost=\"%s\"\nport=%d\nname=\"%s\"\nuser=\"%s\"\npass=\"%s\"\n[app]\nurl=\"https://exemple.test\"\nenv=\"production\"\n"
            . "[admin]\nfirst_name=\"Anne\"\nlast_name=\"Durand\"\nemail=\"anne@exemple.test\"\npassword=\"Un-Mot-De-Passe-9\"\n"
            . "[patient]\nfirst_name=\"Jeanne\"\nlast_name=\"Martin\"\nbirth_date=\"1939-02-03\"\ngender=\"F\"\n",
            Config::get('db.host'), Config::get('db.port'), $db, Config::get('db.user'), Config::get('db.pass')
        ));

        $output = [];
        $code = 1;
        exec(sprintf('%s %s --config=%s --output-config=%s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($root . '/bin/setup.php'), escapeshellarg($ini), escapeshellarg($cfg)), $output, $code);
        $assert($code === 0, 'Installation: bin/setup.php aboutit sur une base vide (' . ($code === 0 ? 'ok' : end($output)) . ')');

        if ($code === 0) {
            $q = static fn(string $sql): string => (string) $server->query($sql)->fetchColumn();
            $assert($q("SELECT gender FROM `{$db}`.patients WHERE id = 1") === 'F', 'Installation: la fiche patient est créée');
            $assert($q("SELECT COUNT(*) FROM `{$db}`.measure_types WHERE code = 'glycemia'") === '1', 'Installation: la saisie de glycémie est disponible');
            $assert($q("SELECT COUNT(*) FROM `{$db}`.measure_types WHERE code = 'weight' AND crit_low IS NULL") === '1', 'Installation: aucun seuil de poids du patient de démonstration');
            $assert((int) $q("SELECT COUNT(*) FROM `{$db}`.care_items") === 6, 'Installation: les soins rapides sont disponibles');
            $assert(
                (int) $q("SELECT COUNT(*) FROM `{$db}`.migrations") === count(glob($root . '/database/migrations/*.sql') ?: []),
                'Installation: les migrations sont marquées comme appliquées (mises à jour possibles)'
            );
        }

        // Sans identité ni mot de passe fournis, aucune valeur par défaut ne doit être inventée
        file_put_contents($ini, str_replace('password="Un-Mot-De-Passe-9"', '', (string) file_get_contents($ini)));
        @unlink($cfg);
        $server->exec("DROP DATABASE IF EXISTS `{$db}`");
        exec(sprintf('%s %s --config=%s --output-config=%s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($root . '/bin/setup.php'), escapeshellarg($ini), escapeshellarg($cfg)), $output, $code);
        $assert($code !== 0 && !is_file($cfg), 'Installation: sans mot de passe administrateur fourni, l’installation est refusée');

        $server->exec("DROP DATABASE IF EXISTS `{$db}`");
        @unlink($ini);
        @unlink($cfg);
    }

    private static function patientCivility(callable $assert): void
    {
        $pdo = Database::connection();
        $original = $pdo->query('SELECT * FROM patients WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $router = self::router();
        Auth::loginUser($pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC), false, 'password');

        $form = self::get($router, '/patient')->body();
        $assert(str_contains($form, 'name="gender"') && str_contains($form, 'name="address"'), 'Fiche patient: civilité et adresse sont modifiables');

        self::post($router, '/patient', [
            'first_name' => 'Jeanne', 'last_name' => 'Martin', 'gender' => 'F', 'address' => '8 rue des Lilas',
            'birth_date' => '1939-02-03', 'diabetes_type' => 'Diabète de type 2', 'hypo_protocol' => 'Protocole de test complet.',
        ]);
        $p = $pdo->query('SELECT gender, address FROM patients WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $assert($p['gender'] === 'F' && $p['address'] === '8 rue des Lilas', 'Fiche patient: civilité et adresse sont enregistrées');

        $pdo->prepare('UPDATE patients SET first_name = ?, last_name = ?, gender = ?, address = ?, birth_date = ?, diabetes_type = ?, hypo_protocol = ? WHERE id = 1')
            ->execute([$original['first_name'], $original['last_name'], $original['gender'], $original['address'], $original['birth_date'], $original['diabetes_type'], $original['hypo_protocol']]);
        Auth::logout();
    }

    private static function router(): Router
    {
        $router = new Router();
        Router::setInstance($router);
        require dirname(__DIR__, 2) . '/routes/web.php';

        return $router;
    }

    private static function get(Router $router, string $path): Response
    {
        return self::dispatch($router, new Request([], [], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '127.0.0.1']));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function post(Router $router, string $path, array $data): Response
    {
        return self::dispatch($router, new Request(
            [],
            $data + ['_csrf' => Csrf::token()],
            [],
            ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '127.0.0.1']
        ));
    }

    private static function dispatch(Router $router, Request $request): Response
    {
        try {
            return $router->dispatch($request);
        } catch (Throwable $e) {
            return ErrorHandler::handleException($e, $request);
        }
    }
}
