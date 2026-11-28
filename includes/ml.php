<?php
/**
 * Runs the trained early-warning model (ml/models/risk_model.json, produced by ml/train_model.py).
 * The model is plain numbers (scaler + logistic-regression weights + ridge weights), so no Python
 * is needed on the web server.
 */
declare(strict_types=1);

final class RiskModel
{
    public const DEFAULT_ARTIFACT = 'ml/models/risk_model.json';
    public const RISKS = ['High Risk', 'Medium Risk', 'Low Risk'];

    private static ?RiskModel $instance = null;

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
            throw new RuntimeException('No active ML model. Run: python ml/train_model.py --csv <dataset.csv>');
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
        foreach (['version', 'features', 'scaler', 'classifier', 'thresholds', 'regressor', 'grade_cutoffs', 'metrics'] as $k) {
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

    /**
     * @param array<string,float|int|string> $scores keys: midterm, assignments, quizzes, participation, projects (0-100)
     * @return array{risk:string, probs:array<string,float>, predictedTotal:float, predictedGrade:string, drivers:array}
     */
    public function predict(array $scores): array
    {
        $keys = $this->featureKeys();
        $x = [];
        foreach ($this->m['features'] as $f) {
            $v = (float) ($scores[$f['key']] ?? 0);
            $x[] = max((float) $f['min'], min((float) $f['max'], $v));
        }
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
        $p = array_map(fn($e) => $e / $sum, $exp);   // [High, Medium, Low]

        $t = $this->m['thresholds'];
        $riskIdx = $p[0] >= $t['high'] ? 0 : (($p[0] + $p[1]) >= $t['medium_or_worse'] ? 1 : 2);

        // ridge regression -> expected final total mark
        $total = $this->m['regressor']['intercept'];
        foreach ($this->m['regressor']['coef'] as $i => $w) {
            $total += $w * $x[$i];
        }
        $total = max(0.0, min(100.0, $total));

        // which inputs push this student towards High Risk (vs Low Risk)?
        $drivers = [];
        foreach ($this->m['features'] as $i => $f) {
            $push = ($this->m['classifier']['coef'][0][$i] - $this->m['classifier']['coef'][2][$i]) * $z[$i];
            $drivers[] = [
                'key' => $f['key'], 'label' => $f['label'], 'value' => round($x[$i], 1),
                'cohortMean' => round((float) $mean[$i], 1), 'push' => round($push, 3),
            ];
        }
        usort($drivers, fn($a, $b) => $b['push'] <=> $a['push']);

        return [
            'risk' => self::RISKS[$riskIdx],
            'probs' => [
                'High Risk' => round($p[0], 4), 'Medium Risk' => round($p[1], 4), 'Low Risk' => round($p[2], 4),
            ],
            'predictedTotal' => round($total, 2),
            'predictedGrade' => $this->gradeFor($total),
            'drivers' => $drivers,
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
            'thresholds' => $m['thresholds'], 'metrics' => $m['metrics'], 'notes' => $m['notes'] ?? [],
        ];
    }
}
