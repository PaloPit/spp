<?php
/**
 * Subject-specific study tips, exam strategies, and learning guides for all catalogue courses.
 *
 * Provides dedicated tips for each of the 10 university subjects, keyword matching,
 * and integration with the AI Academic Assistant.
 */
declare(strict_types=1);

/**
 * Returns the full catalogue of subject tips.
 *
 * @return array<string, array{
 *     code: string,
 *     name: string,
 *     short: string,
 *     icon: string,
 *     summary: string,
 *     topics: list<string>,
 *     study_tips: list<string>,
 *     exam_tips: list<string>,
 *     aliases: list<string>
 * }>
 */
function spp_subject_tips_catalogue(): array
{
    return [
        'BAXI3413' => [
            'code' => 'BAXI3413',
            'name' => 'Natural Language Processing',
            'short' => 'NLP',
            'icon' => '💬',
            'summary' => 'Focuses on computational methods for analyzing, understanding, and generating human language.',
            'topics' => [
                'Text preprocessing: Tokenization, stemming/lemmatization, stop-words, regex, POS tagging',
                'Feature representations: Bag-of-Words (BoW), TF-IDF, N-grams, Word2Vec, GloVe embeddings',
                'Sequence models & Probabilistic models: Hidden Markov Models (HMM), Viterbi algorithm, RNN & LSTM',
                'Modern architectures: Transformer architecture, Multi-head self-attention, BERT, fine-tuning LLMs',
                'NLP Applications & Metrics: Sentiment analysis, machine translation (BLEU score), summarization (ROUGE)'
            ],
            'study_tips' => [
                'Build hands-on pipelines in Python with NLTK, spaCy, and Hugging Face Transformers rather than just memorizing theory.',
                'Practice computing TF-IDF matrices by hand: remember TF(t,d) * log(N / DF(t)).',
                'Trace the Viterbi trellis matrix step-by-step for part-of-speech sequence tagging.',
                'Understand WHY transformers replaced RNNs: self-attention allows full parallelization and avoids vanishing gradients on long sentences.'
            ],
            'exam_tips' => [
                'Always write out calculation formulas clearly (e.g. Laplace/Add-1 smoothing for N-gram probabilities).',
                'In question scenarios, justify your preprocessing choices (e.g. whether lemmatization or stemming fits the task).',
                'For project/lab assessments: clearly document token filtering, train/test split ratios, and evaluate with confusion matrices, Precision, and Recall.'
            ],
            'aliases' => ['natural language processing', 'nlp', 'natural language', 'baxi3413', 'text processing', 'tokenization', 'language model', 'transformers', 'bert']
        ],

        'BAXI2223' => [
            'code' => 'BAXI2223',
            'name' => 'Machine Learning',
            'short' => 'ML',
            'icon' => '🤖',
            'summary' => 'Covers supervised, unsupervised, and reinforcement learning algorithms, model evaluation, and regularisation.',
            'topics' => [
                'Supervised Learning: Linear regression, Logistic regression, Decision Trees, Random Forests, SVM, Naive Bayes',
                'Unsupervised Learning: k-Means clustering, Hierarchical clustering, PCA (dimensionality reduction)',
                'Model Selection & Evaluation: Confusion Matrix, Precision, Recall, F1-Score, ROC-AUC curve',
                'Optimization & Loss: Gradient Descent (Batch, Mini-batch, SGD), Cost functions (MSE, Cross-entropy)',
                'Generalization: Bias-Variance tradeoff, Overfitting vs Underfitting, L1 (Lasso) and L2 (Ridge) regularization, k-fold cross-validation'
            ],
            'study_tips' => [
                'Master evaluation metrics: remember that Accuracy is misleading when classes are imbalanced; know when Recall (e.g. cancer diagnosis) is more critical than Precision.',
                'Practice Decision Tree splitting by calculating Entropy, Information Gain, and Gini Impurity on paper.',
                'Code baseline models from scratch in Python (`scikit-learn`, `numpy`, `pandas`) to understand parameter changes.',
                'Draw the Bias-Variance tradeoff curve: understand how model complexity affects training error vs test error.'
            ],
            'exam_tips' => [
                'Be ready to calculate 2x2 confusion matrix values (TP, FP, TN, FN) and derive Accuracy, Precision, Recall, and Specificity by hand.',
                'When asked how to prevent overfitting: mention regularization (L1/L2), tree pruning, dropout, k-fold cross-validation, and acquiring more data.',
                'Differentiate clearly between L1 (produces sparse weights, feature selection) and L2 (shrinks weights towards zero).'
            ],
            'aliases' => ['machine learning', 'ml', 'baxi2223', 'supervised learning', 'unsupervised learning', 'regression', 'classification', 'svm', 'decision tree', 'overfitting']
        ],

        'BAXI1113' => [
            'code' => 'BAXI1113',
            'name' => 'Artificial Intelligence',
            'short' => 'AI',
            'icon' => '🧠',
            'summary' => 'Foundational principles of intelligent agents, problem-solving via search, adversarial games, and formal knowledge representation.',
            'topics' => [
                'Intelligent Agents: PEAS description (Performance, Environment, Actuators, Sensors), agent types',
                'Uninformed Search: Breadth-First Search (BFS), Depth-First Search (DFS), Uniform Cost Search (UCS), Depth-Limited Search',
                'Informed (Heuristic) Search: Greedy Best-First Search, A* Search (admissibility: h(n) <= h*(n), consistency)',
                'Adversarial Search & Games: Minimax algorithm, Alpha-Beta pruning, evaluation functions',
                'Knowledge Representation & Logic: Propositional logic, First-Order Logic (FOL), inference rules, Resolution, Modus Ponens'
            ],
            'study_tips' => [
                'Practice tracing search algorithms on paper using a table showing: Current Node, Frontier (Open List), and Explored Set (Closed List).',
                'Know the Big-O Time & Space complexities for BFS, DFS, and UCS by heart (branching factor b, depth d, cost m).',
                'Practice Alpha-Beta pruning on game trees from past papers. Remember the golden rule: prune when alpha >= beta.',
                'Convert English sentences into First-Order Logic formulas with correct quantifiers (forall vs exists).'
            ],
            'exam_tips' => [
                'In A* questions, explicitly show f(n) = g(n) + h(n) calculations for every neighbor node at each expansion step.',
                'When demonstrating resolution refutation: convert premises to Conjunctive Normal Form (CNF), negate the conclusion, and derive the empty clause (contradiction).',
                'In Minimax questions, show node values at both MAX and MIN levels clearly.'
            ],
            'aliases' => ['artificial intelligence', 'ai', 'baxi1113', 'search algorithms', 'a* search', 'minimax', 'alpha beta', 'heuristic', 'first order logic']
        ],

        'BAXU2113' => [
            'code' => 'BAXU2113',
            'name' => 'Algorithm Analysis',
            'short' => 'Algorithms',
            'icon' => '⏱️',
            'summary' => 'Mathematical analysis of algorithmic efficiency, Big-O notations, recurrence relations, and algorithm design paradigms.',
            'topics' => [
                'Asymptotic Notation: Big-O (upper bound), Big-Omega (lower bound), Big-Theta (tight bound), growth order comparisons',
                'Recurrence Relations: Master Theorem (all 3 cases), recursion tree method, substitution / induction method',
                'Divide & Conquer: Merge Sort, Quick Sort, Binary Search analysis',
                'Greedy Algorithms: Fractional Knapsack, Huffman Coding, Kruskal & Prim Minimum Spanning Trees, Dijkstra',
                'Dynamic Programming: 0/1 Knapsack, Longest Common Subsequence (LCS), Matrix Chain Multiplication, memoization vs tabulation',
                'Complexity Classes: P, NP, NP-Complete, reduction concept'
            ],
            'study_tips' => [
                'Memorize the growth rate hierarchy: 1 < log n < sqrt(n) < n < n log n < n^2 < n^3 < 2^n < n!.',
                'Master the Master Theorem template: T(n) = a*T(n/b) + f(n); compare n^(log_b a) with f(n) immediately.',
                'For Dynamic Programming, always formulate the 4 steps: (1) define subproblem, (2) write recurrence relation, (3) set base cases, (4) trace table values.',
                'Line-by-line loop analysis: single loop = O(n), nested loop = O(n^2), loop multiplying/dividing by 2 = O(log n).'
            ],
            'exam_tips' => [
                'When proving f(n) = O(g(n)) by definition, clearly identify the constants c > 0 and n0 >= 1 satisfying f(n) <= c*g(n) for all n >= n0.',
                'Show every step when filling 2D DP matrices (e.g. LCS or Knapsack) and trace back arrows to highlight the optimal subset.',
                'In Huffman coding questions, write the frequency table, draw the prefix tree clearly, and list binary codes for each character.'
            ],
            'aliases' => ['algorithm analysis', 'algorithms', 'algorithm', 'algo', 'aa', 'baxu2113', 'big o', 'time complexity', 'space complexity', 'master theorem', 'dynamic programming', 'recurrence']
        ],

        'BAXU3113' => [
            'code' => 'BAXU3113',
            'name' => 'Object-Oriented Programming',
            'short' => 'OOP',
            'icon' => '🧱',
            'summary' => 'Object-oriented software design, the four pillars of OOP, SOLID design principles, inheritance, polymorphism, and design patterns.',
            'topics' => [
                'The Four Pillars: Encapsulation (data hiding, access modifiers), Abstraction, Inheritance, Polymorphism',
                'Polymorphism Mechanisms: Method overloading (compile-time) vs Method overriding (runtime dynamic dispatch)',
                'Class Architecture: Abstract classes vs Interfaces, static methods and variables, constructors and chaining (super, this)',
                'UML Class Modeling: Association, Aggregation (hollow diamond), Composition (filled diamond), Generalization/Inheritance',
                'Robust Programming: Exception handling (try, catch, finally, custom exceptions), Collections Framework, Generics',
                'Design Principles: SOLID principles (Single Responsibility, Open/Closed, Liskov, Interface Segregation, Dependency Inversion)'
            ],
            'study_tips' => [
                'Practice writing complete class definitions by hand on paper without using an IDE to build muscle memory for exams.',
                'Draw stack vs heap memory diagrams: understand where reference variables live (stack) vs where actual objects live (heap).',
                'Learn the key distinction between Abstract Classes (can have instance state and implemented methods; single inheritance) and Interfaces (contract specification; multiple implementation).',
                'Practice refactoring messy code into clean SOLID classes with clear single responsibilities.'
            ],
            'exam_tips' => [
                'In code-tracing questions, pay close attention to runtime dynamic dispatch: which overridden method runs depends on the object type at runtime, NOT the reference variable type.',
                'Include all syntax details: access modifiers (public/private/protected), return types, parameter lists, and correct constructor names.',
                'In UML questions, remember: solid arrow for inheritance, dashed arrow with hollow triangle for interface implementation.'
            ],
            'aliases' => ['object oriented programming', 'object-oriented programming', 'object oriented', 'oop', 'baxu3113', 'encapsulation', 'polymorphism', 'inheritance', 'abstraction', 'solid', 'uml', 'classes and objects']
        ],

        'BAXU1213' => [
            'code' => 'BAXU1213',
            'name' => 'Operating System',
            'short' => 'OS',
            'icon' => '💻',
            'summary' => 'Computer system organization, processes, threads, CPU scheduling, concurrency, deadlocks, and virtual memory management.',
            'topics' => [
                'Process & Thread Management: Process states, Process Control Block (PCB), context switching, multi-threading models',
                'CPU Scheduling: FCFS, Shortest Job First (SJF/SRTF), Priority scheduling, Round Robin (time quantum trade-offs)',
                'Process Synchronization: Race conditions, Critical Section Problem (Mutual Exclusion, Progress, Bounded Waiting), Semaphores, Mutex, Monitors',
                'Deadlocks: 4 necessary conditions (Mutual Exclusion, Hold & Wait, No Preemption, Circular Wait), Banker\'s Algorithm for avoidance, detection & recovery',
                'Memory Management: Contiguous allocation, Paging, Segmentation, Translation Lookaside Buffer (TLB), Virtual Memory, Page replacement algorithms (FIFO, LRU, Optimal)',
                'Storage & File Systems: Disk scheduling (FCFS, SSTF, SCAN, C-SCAN), file allocation methods'
            ],
            'study_tips' => [
                'Practice drawing Gantt charts for CPU scheduling algorithms under timed conditions. Write out step-by-step Turnaround Time and Waiting Time formulas.',
                'Master Banker\'s Algorithm: compute the Need matrix (Need = Max - Allocation), then trace the Available vector and find the Safe Sequence step-by-step.',
                'Practice page replacement string traces (e.g., 7, 0, 1, 2, 0, 3...) for FIFO, LRU, and Optimal; count page faults accurately.',
                'Understand how the Time Quantum in Round Robin affects performance: too large behaves like FCFS; too small causes excessive context-switch overhead.'
            ],
            'exam_tips' => [
                'Memorize the standard formulas: Turnaround Time = Completion Time - Arrival Time; Waiting Time = Turnaround Time - Burst Time.',
                'In Banker\'s algorithm: always write down the Available vector after each process completes and releases its allocated resources.',
                'For synchronization questions, clearly show that your solution satisfies all 3 Critical Section criteria (Mutual Exclusion, Progress, Bounded Waiting).'
            ],
            'aliases' => ['operating systems', 'operating system', 'os', 'baxu1213', 'cpu scheduling', 'deadlock', 'banker', 'paging', 'virtual memory', 'semaphore', 'round robin', 'gantt chart']
        ],

        'BAXI1213' => [
            'code' => 'BAXI1213',
            'name' => 'Linear Algebra & Discrete Mathematics',
            'short' => 'Maths',
            'icon' => '➗',
            'summary' => 'Mathematical foundations of computer science: vector spaces, matrix theory, systems of equations, set theory, induction, and graph theory.',
            'topics' => [
                'Linear Algebra: Matrix operations, Gaussian and Gauss-Jordan elimination, Determinants, Matrix Inverses, Vector spaces, Eigenvalues & Eigenvectors',
                'Set Theory & Relations: Sets, Cartesian products, Equivalence relations, Equivalence classes, Partial order sets (Posets, Hasse diagrams)',
                'Mathematical Induction: Proof by weak and strong mathematical induction, recurrence relation proofs',
                'Propositional & Predicate Logic: Truth tables, logical equivalences, tautology, quantifiers (forall, exists), rules of inference',
                'Combinatorics & Counting: Permutations, Combinations, Pigeonhole Principle, Binomial Theorem',
                'Graph Theory: Graphs, Trees, Adjacency & Incidence matrices, Eulerian and Hamiltonian paths/circuits, Planar graphs'
            ],
            'study_tips' => [
                'Practice Gaussian elimination and matrix operations with pen and paper daily: arithmetic sign slips are the #1 source of lost marks.',
                'Follow the strict 3-step proof template for Mathematical Induction: (1) Base Step (n=1), (2) Inductive Hypothesis (assume true for n=k), (3) Inductive Step (prove true for n=k+1).',
                'To verify eigenvalues: check that Trace(A) = sum of eigenvalues, and Det(A) = product of eigenvalues.',
                'Draw Hasse diagrams and directed graphs to easily verify reflexivity, symmetry, and transitivity in relation questions.'
            ],
            'exam_tips' => [
                'In row reduction operations, write down the row operations performed beside each step (e.g. R2 -> R2 - 2*R1) to secure method marks.',
                'In induction proofs, conclude with a clear formal sentence: "Therefore, by the principle of mathematical induction, P(n) is true for all integers n >= 1."',
                'Check truth tables systematically: 2^n rows for n propositional variables; evaluate sub-expressions in organized columns.'
            ],
            'aliases' => ['linear algebra & discrete mathematics', 'linear algebra and discrete mathematics', 'linear algebra', 'discrete mathematics', 'discrete math', 'maths', 'math', 'ladm', 'discrete', 'baxi1213', 'matrix', 'eigenvalue', 'eigenvector', 'induction', 'truth table', 'graph theory']
        ],

        'BAXI2123' => [
            'code' => 'BAXI2123',
            'name' => 'Computational Intelligence',
            'short' => 'CI',
            'icon' => '⚡',
            'summary' => 'Bio-inspired and nature-inspired computing: fuzzy systems, artificial neural networks, evolutionary computation, and swarm intelligence.',
            'topics' => [
                'Fuzzy Logic & Systems: Crisp sets vs Fuzzy sets, Membership functions (triangular, trapezoidal, Gaussian), Fuzzy operators (intersection/min, union/max, complement)',
                'Fuzzy Inference Systems: Mamdani and Sugeno architectures, Fuzzification, Rule evaluation, Aggregation, Defuzzification methods (Centroid / Center of Gravity, Bisector, MOM)',
                'Artificial Neural Networks: Biological vs artificial neurons, Perceptron learning rule, Multi-Layer Perceptron (MLP), Backpropagation error gradient, Activation functions (Sigmoid, ReLU, Tanh)',
                'Evolutionary Algorithms: Genetic Algorithms (GA) architecture, Chromosome representations, Selection schemes (Roulette Wheel, Tournament), Crossover operators, Mutation',
                'Swarm Intelligence: Particle Swarm Optimization (PSO - velocity & position updates), Ant Colony Optimization (ACO - pheromone update and evaporation)'
            ],
            'study_tips' => [
                'Practice calculating fuzzy operations by hand: intersection = min(uA, uB), union = max(uA, uB), complement = 1 - uA.',
                'Master Centroid (Center of Gravity) defuzzification: calculate crisp output z* = sum(u(z) * z) / sum(u(z)) for discrete values or split geometry.',
                'Draw the computational graph of a single neuron: Inputs -> Weights & Biases -> Summing Junction (net = sum(w*x) + b) -> Activation f(net) -> Output.',
                'Trace 1 generation of a Genetic Algorithm: compute relative fitness percentages, simulate a roulette wheel spin, and apply single-point crossover.'
            ],
            'exam_tips' => [
                'In fuzzy inference problems, sketch the clipped or scaled output fuzzy shapes clearly before calculating the defuzzified value.',
                'In neural network questions, write down the gradient descent weight update rule: w_new = w_old + eta * delta * input.',
                'In PSO questions, label the cognitive component (pbest) and social component (gbest) in the velocity update equation.'
            ],
            'aliases' => ['computational intelligence', 'ci', 'baxi2123', 'fuzzy logic', 'fuzzy', 'genetic algorithm', 'neural network', 'pso', 'swarm intelligence', 'defuzzification']
        ],

        'BAXI3533' => [
            'code' => 'BAXI3533',
            'name' => 'Artificial Intelligence Project Management',
            'short' => 'AI PM',
            'icon' => '📋',
            'summary' => 'Methodologies, data governance, and life-cycle strategies for managing and delivering real-world artificial intelligence and data science projects.',
            'topics' => [
                'AI Project Life Cycle: CRISP-DM methodology (Business Understanding, Data Understanding, Data Preparation, Modeling, Evaluation, Deployment)',
                'Methodology Comparison: Traditional Waterfall vs Agile/Scrum vs CRISP-DM for AI/ML development',
                'Data Management & Governance: Data acquisition, labeling, data drift, concept drift, data quality dimensions (completeness, accuracy, consistency)',
                'Ethics & Compliance: AI bias, fairness, transparency, explainability (XAI), privacy regulations (PDPA, GDPR), intellectual property',
                'Risk & Cost Management: Compute resource planning (GPU/cloud cost estimation), handling non-deterministic models, technical debt in ML systems',
                'Deployment & Monitoring: Model deployment strategies (APIs, edge), continuous monitoring, model decay, automated retraining pipelines'
            ],
            'study_tips' => [
                'Structure case study answers strictly around the CRISP-DM cycle: start with business metrics before jumping into technical models.',
                'Know why traditional software PM fails for AI: AI projects are exploratory, non-deterministic, and heavily dependent on changing data distributions.',
                'Learn how to differentiate Data Drift (input features change) from Concept Drift (relationship between features and target changes).',
                'Memorize the trade-offs between cloud model deployment (high scalability, recurring cost) vs edge deployment (low latency, hardware limits).'
            ],
            'exam_tips' => [
                'In scenario/case study questions, always connect business goals (revenue, time saved, safety) directly to technical evaluation metrics (Recall vs Precision, latency).',
                'Include monitoring plans for post-deployment: mention automated alert thresholds for accuracy drops and scheduled data retraining.',
                'Highlight ethical safeguards: mention bias audits, explainability techniques (SHAP/LIME), and data protection compliance.'
            ],
            'aliases' => ['artificial intelligence project management', 'ai project management', 'project management', 'aipm', 'ai pm', 'pm', 'baxi3533', 'crisp dm', 'agile for ai', 'data drift', 'concept drift', 'ai governance', 'ai ethics']
        ],

        'BAXU1233' => [
            'code' => 'BAXU1233',
            'name' => 'Graphic Visualization & Computational Modeling',
            'short' => 'Graphics & Modeling',
            'icon' => '📈',
            'summary' => 'Computer graphics mathematics, 2D/3D geometric transformations, rendering pipelines, numerical simulation, and data visualization techniques.',
            'topics' => [
                'Geometric Transformations: 2D & 3D Translation, Scaling, Rotation, Reflection, Shear using homogeneous coordinate matrices',
                'Composite Transformations: Matrix multiplication order (transformations are non-commutative!), rotation about an arbitrary point (xf, yf)',
                'Graphics Pipeline & Viewing: Window-to-viewport mapping, World coordinates vs Normalized device coordinates, Orthographic vs Perspective projections',
                'Rasterization & Algorithms: Bresenham\'s Line & Circle Generation algorithms, DDA line algorithm, Cohen-Sutherland line clipping',
                'Illumination & Shading: Ambient, Diffuse (Lambert\'s cosine law), Specular (Phong reflection model), Gouraud vs Phong shading',
                'Computational Modeling: Numerical integration (Euler\'s method, Runge-Kutta RK4), Monte Carlo simulations, differential equations modeling'
            ],
            'study_tips' => [
                'Practice matrix multiplications for composite transformations: remember to translate to the origin FIRST, apply rotation/scale, and translate back!',
                'Practice filling the Bresenham line table: decision parameter p_k, coordinate updates (x_{k+1}, y_{k+1}), and parameter increment rules.',
                'Understand homogeneous coordinates: why points use [x, y, 1]^T to allow translation to be expressed as a matrix multiplication.',
                'Work through Euler\'s method for differential equations: y_{n+1} = y_n + h * f(x_n, y_n) step-by-step for 3-4 iterations.'
            ],
            'exam_tips' => [
                'Always write out transformation matrices clearly before multiplying; showing intermediate matrix products guarantees partial marks.',
                'In Cohen-Sutherland line clipping, write down the 4-bit region codes (Top, Bottom, Right, Left) and compute bitwise AND.',
                'For data visualization questions, justify chart choices based on data characteristics (e.g. scatter plots for correlation, boxplots for distributions).'
            ],
            'aliases' => ['graphic visualization & computational modeling', 'graphic visualization and computational modeling', 'graphic visualization', 'computational modeling', 'computer graphics', 'graphics', 'gvcm', 'gv', 'baxu1233', 'bresenham', 'homogeneous coordinates', 'transformations', 'euler method', 'phong shading', 'visualization']
        ],
    ];
}

/**
 * Finds a specific subject from a user query or course code.
 *
 * @param string $query Query text or course code
 * @return array<string, mixed>|null Matched subject array or null
 */
function spp_find_subject_tip(string $query): ?array
{
    $q = mb_strtolower(trim($query));
    $catalogue = spp_subject_tips_catalogue();

    // 1. Exact or partial match on course code (e.g. "BAXI3413", "3413")
    foreach ($catalogue as $code => $sub) {
        $cleanCode = mb_strtolower($code);
        if (str_contains($q, $cleanCode) || str_contains($q, substr($cleanCode, 4))) {
            return $sub;
        }
    }

    // 2. Match on full course name
    foreach ($catalogue as $sub) {
        if (str_contains($q, mb_strtolower($sub['name']))) {
            return $sub;
        }
    }

    // 3. Match on aliases/keywords (longest first so "ai project management" beats "ai")
    $allAliases = [];
    foreach ($catalogue as $sub) {
        foreach ($sub['aliases'] as $alias) {
            $allAliases[] = ['alias' => $alias, 'len' => mb_strlen($alias), 'sub' => $sub];
        }
    }
    usort($allAliases, fn($a, $b) => $b['len'] <=> $a['len']);

    foreach ($allAliases as $item) {
        if (preg_match('/\b' . preg_quote($item['alias'], '/') . '\b/u', $q)) {
            return $item['sub'];
        }
    }

    return null;
}

/**
 * Formats full in-depth study and exam tips for a given subject.
 *
 * @param array<string, mixed> $sub
 * @return string Formatted Markdown response
 */
function spp_format_subject_tip(array $sub): string
{
    $r = "{$sub['icon']} **Study & Exam Guide: {$sub['code']} – {$sub['name']}**\n\n";
    $r .= "💡 *\"{$sub['summary']}\"*\n\n";

    $r .= "📌 **Core Topics to Master:**\n";
    foreach ($sub['topics'] as $topic) {
        $r .= "• $topic\n";
    }

    $r .= "\n🎯 **How to Study Effectively:**\n";
    foreach ($sub['study_tips'] as $i => $tip) {
        $num = $i + 1;
        $r .= "$num. $tip\n";
    }

    $r .= "\n📝 **Exam & Practical Assessment Tips:**\n";
    foreach ($sub['exam_tips'] as $tip) {
        $r .= "• $tip\n";
    }

    $r .= "\n💡 *Want advice on another course? Ask \"Tips for Machine Learning\", \"Tips for Algorithms\", etc.*";
    return $r;
}

/**
 * Generates an organized summary of all 10 subjects in the catalogue.
 *
 * @return string Formatted Markdown overview
 */
function spp_all_subjects_summary(): string
{
    $catalogue = spp_subject_tips_catalogue();
    $r = "📚 **Study Tips Catalogue for All Subjects**\n\n";
    $r .= "Here are quick golden tips for every course. Ask me for in-depth tips on any specific course (e.g. *\"Tips for NLP\"* or *\"Tips for BAXI2223\"*)!\n\n";

    foreach ($catalogue as $sub) {
        $topStudy = $sub['study_tips'][0] ?? 'Focus on practice questions.';
        $r .= "{$sub['icon']} **{$sub['code']} - {$sub['name']}** ({$sub['short']})\n";
        $r .= "  • **Key Strategy:** $topStudy\n";
        $r .= "  • **Best Tip:** " . ($sub['exam_tips'][0] ?? 'Show all steps.') . "\n\n";
    }

    $r .= "💬 *Type \"Tips for [Subject Name or Code]\" to get the complete syllabus breakdown and exam guide!*";
    return $r;
}

/**
 * Checks if a message is asking for subject-specific tips.
 *
 * @param string $q Normalized query
 * @return bool
 */
function spp_is_subject_tips_query(string $q): bool
{
    $askingTips = preg_match('/\b(tips?|guide|how to (study|pass|score|revise|prepare|master)|study (tips|guide|plan)|advice|notes|syllabus)\b/u', $q);
    $askingAll = preg_match('/\b(each (subject|course)|all (subjects|courses)|every (subject|course)|list (subjects|courses|tips))\b/u', $q);
    $mentionsSubject = preg_match('/\b(subject|course|class|subjects|courses|classes)\b/u', $q);

    return ($askingTips && ($mentionsSubject || spp_find_subject_tip($q) !== null)) || $askingAll;
}
