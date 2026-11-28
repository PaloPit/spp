<?php
/**
 * Runs the trained early-warning model (ml/models/risk_model.json).
 *
 * Current model: the team's tuned Random Forest (ml/model_training.ipynb), converted by ml/export_forest.py into
 * ml/models/random_forest.bin. The 300 trees are plain numbers that this class walks itself, so no Python is needed on
 * the web server. Optionally the same forest can be served by the team's Flask service (ml/service/predict_api.py):
 * set 'ml' => ['driver' => 'service'] in config.php.
 *
 * The predicted final mark comes from a ridge regression stored in the same JSON file.
 * Older logistic-regression files (ml/archive/) still load.
 */
declare(strict_types=1);

final class RiskModel
{
    public const DEFAULT_ARTIFACT = 'ml/models/risk_model.json';
    public const RISKS = ['High Risk', 'Medium Risk', 'Low Risk'];

    private static ?RiskModel $instance = null;
    private const FOREST_HEADER = 28;     // magic(4) + 6 x u32
    private const NODE_BYTES = 17;        // i8 feature, f8 threshold, u32 left, u32 right
    /** @var array{bin:string,trees:int,nodes:int,leaves:int,classes:int,roots:int[],nodeOff:int,leafOff:int}|null */
    private static ?array $forest = null;

    private function __construct(private array $m, public readonly int $id, public readonly string $artifact)
    {
    }

    /** The active model. Registers the default artifact in `ml_models` if it is new (e.g. after retraining). */
    public static function active(): self
    {
        if (self::$instance) {
            return self::$instance;
        }
        $root = dirname(__DIR__);
        $default = $root . '/' . self::DEFAULT_ARTIFACT;
        if (is_file($default)) {
            $data = self::readArtifact($default);
            $st = db()->prepare('SELECT id FROM ml_models WHERE version = ?');
            $st->execute([$data['version']]);
            if (!$st->fetch()) {
                self::register(self::DEFAULT_ARTIFACT, true);
            }
        }
        $row = db()->query('SELECT id, artifact_path FROM ml_models WHERE is_active = 1 ORDER BY id DESC LIMIT 1')->fetch();
        if (!$row) {
            throw new RuntimeException('No active ML model. Run: python ml/export_forest.py --rf <random_forest_tuned.joblib> (see ml/README.md)');
        }
        $path = $root . '/' . $row['artifact_path'];
        if (!is_file($path)) {
            throw new RuntimeException('Model file missing: ' . $row['artifact_path']);
        }
        return self::$instance = new self(self::readArtifact($path), (int) $row['id'], $row['artifact_path']);
    }

    /** Insert a model file into the registry (and make it the active one). Returns the model id. */
    public static function register(string $relativePath, bool $activate = true): int
    {
        $data = self::readArtifact(dirname(__DIR__) . '/' . $relativePath);
        $pdo = db();
        $st = $pdo->prepare('SELECT id FROM ml_models WHERE version = ?');
        $st->execute([$data['version']]);
        $id = (int) $st->fetchColumn();
        if (!$id) {
            $h = $data['metrics']['holdout'] ?? [];
            $pdo->prepare(
                'INSERT INTO ml_models (name, version, algorithm, artifact_path, trained_rows, accuracy, high_risk_recall, metrics, is_active, trained_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
            )->execute([
                $data['name'], $data['version'], $data['algorithm'], $relativePath, $data['trained_on_rows'],
                $h['accuracy'] ?? null, $h['high_risk_recall'] ?? null,
                json_encode($data['metrics'], JSON_UNESCAPED_UNICODE),
                date('Y-m-d H:i:s', strtotime($data['trained_at'])),
            ]);
            $id = (int) $pdo->lastInsertId();
        }
        if ($activate) {
            $pdo->exec('UPDATE ml_models SET is_active = 0');
            $pdo->prepare('UPDATE ml_models SET is_active = 1 WHERE id = ?')->execute([$id]);
        }
        self::$instance = null;
        return $id;
    }

    private static function readArtifact(string $path): array
    {
        $data = json_decode((string) file_get_contents($path), true);
        $need = ['version', 'features', 'scaler', 'regressor', 'grade_cutoffs', 'metrics'];
        $need = array_merge($need, is_array($data) && isset($data['forest']) ? ['forest', 'driver_weights'] : ['classifier', 'thresholds']);
        foreach ($need as $k) {
            if (!is_array($data) || !array_key_exists($k, $data)) {
                throw new RuntimeException("Invalid model file ($path): missing '$k'");
            }
        }
        return $data;
    }

    /** @return string[] feature keys in model order */
    public function featureKeys(): array
    {
        return array_column($this->m['features'], 'key');
    }

    /** Marks clamped to 0-100 and in model order. @return float[] */
    private function inputs(array $scores): array
    {
        $x = [];
        foreach ($this->m['features'] as $f) {
            $v = (float) ($scores[$f['key']] ?? 0);
            $x[] = max((float) $f['min'], min((float) $f['max'], $v));
        }
        return $x;
    }

    /**
     * Cheap "why this prediction" factors (no model run): how far each mark is from the cohort average, positive = pushes
     * the risk UP. For the forest the distance is weighed by how much the forest relies on that assessment.
     * @return array<int,array{key:string,label:string,value:float,cohortMean:float,push:float}>
     */
    public function drivers(array $scores): array
    {
        $x = $this->inputs($scores);
        $mean = $this->m['scaler']['mean'];
        $scale = $this->m['scaler']['scale'];
        $drivers = [];
        foreach ($this->m['features'] as $i => $f) {
            $z = ($x[$i] - $mean[$i]) / $scale[$i];
            if (isset($this->m['forest'])) {
                $push = -$z * (float) ($this->m['driver_weights'][$f['key']] ?? 0);
            } else {
                $push = ($this->m['classifier']['coef'][0][$i] - $this->m['classifier']['coef'][2][$i]) * $z;
            }
            $drivers[] = [
                'key' => $f['key'], 'label' => $f['label'], 'value' => round($x[$i], 1),
                'cohortMean' => round((float) $mean[$i], 1), 'push' => round($push, 3),
            ];
        }
        usort($drivers, fn($a, $b) => $b['push'] <=> $a['push']);
        return $drivers;
    }

    /**
     * @param array<string,float|int|string> $scores keys: midterm, assignments, quizzes, participation, projects (0-100)
     * @return array{risk:string, probs:array<string,float>, predictedTotal:float, predictedGrade:string, drivers:array}
     */
    public function predict(array $scores): array
    {
        $x = $this->inputs($scores);

        if (isset($this->m['forest'])) {
            [$probs, $risk] = $this->forestPredict($x);        // [High, Medium, Low] probabilities and the winning class
        } else {
            $mean = $this->m['scaler']['mean'];
            $scale = $this->m['scaler']['scale'];
            $z = [];
            foreach ($x as $i => $v) {
                $z[] = ($v - $mean[$i]) / $scale[$i];
            }
            // multinomial logistic regression -> softmax
            $logits = [];
            foreach ($this->m['classifier']['coef'] as $c => $w) {
                $s = $this->m['classifier']['intercept'][$c];
                foreach ($w as $i => $wi) {
                    $s += $wi * $z[$i];
                }
                $logits[] = $s;
            }
            $max = max($logits);
            $exp = array_map(fn($l) => exp($l - $max), $logits);
            $sum = array_sum($exp);
            $probs = array_map(fn($e) => $e / $sum, $exp);   // [High, Medium, Low]
            $t = $this->m['thresholds'];
            $risk = self::RISKS[$probs[0] >= $t['high'] ? 0 : (($probs[0] + $probs[1]) >= $t['medium_or_worse'] ? 1 : 2)];
        }

        // ridge regression -> expected final total mark
        $total = $this->m['regressor']['intercept'];
        foreach ($this->m['regressor']['coef'] as $i => $w) {
            $total += $w * $x[$i];
        }
        $total = max(0.0, min(100.0, $total));

        return [
            'risk' => $risk,
            'probs' => [
                'High Risk' => round($probs[0], 4), 'Medium Risk' => round($probs[1], 4), 'Low Risk' => round($probs[2], 4),
            ],
            'predictedTotal' => round($total, 2),
            'predictedGrade' => $this->gradeFor($total),
            'drivers' => $this->drivers($scores),
        ];
    }

    // ------------------------------------------------------------------ random forest

    /** @return array{0:float[],1:string} probabilities ordered [High, Medium, Low] and the risk label (the class with the most votes) */
    private function forestPredict(array $x): array
    {
        $names = $this->m['forest']['classes'];            // the forest's own class order, e.g. High, Low, Medium
        $cfg = $GLOBALS['SPP_CONFIG']['ml'] ?? [];
        $byClass = $label = null;
        if (($cfg['driver'] ?? 'local') === 'service') {
            [$byClass, $label] = $this->serviceProbs($x, (string) ($cfg['service_url'] ?? 'http://127.0.0.1:5000'), (int) ($cfg['service_timeout'] ?? 5));
        }
        if ($byClass === null) {
            $byClass = $this->localForestProbs($x, count($names));
            // argmax over the forest's class order; the first of equal classes wins, exactly like numpy.argmax
            $best = 0;
            foreach ($byClass as $i => $p) {
                if ($p > $byClass[$best]) {
                    $best = $i;
                }
            }
            $label = $names[$best];
        }
        $probs = [];
        foreach (self::RISKS as $risk) {
            $probs[] = (float) $byClass[array_search($risk, $names, true)];
        }
        return [$probs, $label];
    }

    /** Average the class probabilities of every tree. @return float[] indexed like forest.classes */
    private function localForestProbs(array $x, int $nClasses): array
    {
        $F = self::loadForest($this->m['forest']);
        $bin = $F['bin'];
        // scikit-learn compares a 32-bit float copy of each mark with the split thresholds
        $x32 = [];
        foreach ($x as $v) {
            $x32[] = unpack('g', pack('g', $v))[1];
        }
        $sum = array_fill(0, $nClasses, 0.0);
        $nodeFmt = 'cf/et/Vl/Vr';
        foreach ($F['roots'] as $root) {
            $i = $root;
            while (true) {
                $n = unpack($nodeFmt, $bin, $F['nodeOff'] + $i * self::NODE_BYTES);
                if ($n['f'] < 0) {
                    $leaf = unpack('e' . $nClasses, $bin, $F['leafOff'] + $n['l'] * 8 * $nClasses);
                    foreach ($sum as $c => $_) {
                        $sum[$c] += $leaf[$c + 1];
                    }
                    break;
                }
                $i = $x32[$n['f']] <= $n['t'] ? $n['l'] : $n['r'];
            }
        }
        $trees = count($F['roots']);
        return array_map(fn($v) => $v / $trees, $sum);
    }

    /**
     * Ask the team's Flask service (ml/service/predict_api.py).
     * @return array{0:?float[],1:?string} [probabilities in forest class order, risk label]; [null, null] = unreachable, so the caller uses the local forest
     */
    private function serviceProbs(array $x, string $url, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            return [null, null];
        }
        $payload = [];
        foreach (['midterm_score', 'assignment_avg', 'quiz_avg', 'participation_score', 'projects_score'] as $i => $name) {
            $payload[$name] = $x[$i];
        }
        $ch = curl_init(rtrim($url, '/') . '/predict');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => max(1, $timeout),
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $d = $body === false ? null : json_decode((string) $body, true);
        if ($status !== 200 || !is_array($d) || !isset($d['probabilities'], $d['risk'])) {
            error_log('[SPP] Prediction service unavailable, using the built-in forest.');
            return [null, null];
        }
        $out = [];
        foreach ($this->m['forest']['classes'] as $i => $risk) {
            $key = explode(' ', $risk)[0];                  // "High Risk" -> "High"
            if (!isset($d['probabilities'][$key])) {
                return [null, null];
            }
            $out[$i] = (float) $d['probabilities'][$key];
        }
        return [$out, $d['risk'] . ' Risk'];
    }

    /** Read ml/models/random_forest.bin once per request and check it is intact. */
    private static function loadForest(array $meta): array
    {
        if (self::$forest !== null) {
            return self::$forest;
        }
        $path = dirname(__DIR__) . '/ml/models/' . $meta['file'];
        $bin = is_file($path) ? file_get_contents($path) : false;
        if ($bin === false) {
            throw new RuntimeException('Model file missing: ml/models/' . $meta['file']);
        }
        if (strlen($bin) !== (int) $meta['bytes'] || substr($bin, 0, 4) !== 'SPPF') {
            throw new RuntimeException('ml/models/' . $meta['file'] . ' is damaged or incomplete. Upload it again in BINARY mode (an FTP client in text/ASCII mode corrupts it).');
        }
        $h = unpack('Vversion/Vtrees/Vnodes/Vleaves/Vfeatures/Vclasses', $bin, 4);
        $roots = array_values(unpack('V' . $h['trees'], $bin, self::FOREST_HEADER));
        $nodeOff = self::FOREST_HEADER + 4 * $h['trees'];
        return self::$forest = [
            'bin' => $bin, 'trees' => $h['trees'], 'nodes' => $h['nodes'], 'leaves' => $h['leaves'], 'classes' => $h['classes'],
            'roots' => $roots, 'nodeOff' => $nodeOff, 'leafOff' => $nodeOff + $h['nodes'] * self::NODE_BYTES,
        ];
    }

    public function gradeFor(float $total): string
    {
        foreach ($this->m['grade_cutoffs'] as $grade => $cut) {   // A, B, C, D in descending order
            if ($total >= $cut) {
                return $grade;
            }
        }
        return 'F';
    }

    /** Actual total mark once the final exam score is known (same weighting as the dataset). */
    public function actualTotal(array $scores, float $final): float
    {
        $w = $this->m['final_weights'];
        $t = $final * $w['final'];
        foreach (['midterm', 'assignments', 'quizzes', 'participation', 'projects'] as $k) {
            $t += (float) ($scores[$k] ?? 0) * $w[$k];
        }
        return round($t, 2);
    }

    /** Model description + honest evaluation numbers for the dashboards. */
    public function publicInfo(): array
    {
        $m = $this->m;
        return [
            'id' => $this->id, 'name' => $m['name'], 'version' => $m['version'], 'algorithm' => $m['algorithm'],
            'trainedAt' => $m['trained_at'], 'trainedRows' => $m['trained_on_rows'], 'target' => $m['target'],
            'features' => $m['features'], 'cohortMeans' => array_combine($this->featureKeys(), array_map(fn($v) => round((float) $v, 1), $m['scaler']['mean'])),
            'thresholds' => $m['thresholds'] ?? null, 'metrics' => $m['metrics'], 'notes' => $m['notes'] ?? [],
        ];
    }
}
