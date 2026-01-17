<?php
/**
 * Plugin Name: Teacher Evaluation Survey
 * Description: Create teacher-wise multiple choice surveys with admin dashboard and student submission.
 * Version: 8.10
 * Author: MK.RABBANI(Website manager)
 */

if (!defined('ABSPATH')) exit;

define('TES_PATH', plugin_dir_path(__FILE__));
define('TES_URL', plugin_dir_url(__FILE__));


// Include all necessary files
require_once TES_PATH . 'includes/db.php';
require_once TES_PATH . 'includes/admin-menu.php';
require_once TES_PATH . 'includes/admin-teachers.php';
require_once TES_PATH . 'includes/admin-surveys.php';
require_once TES_PATH . 'includes/admin-results.php';
require_once TES_PATH . 'includes/shortcode-survey.php';
require_once TES_PATH . 'includes/admin-questions.php';
require_once TES_PATH . 'includes/admin-students.php';





// Activation hook to create tables
register_activation_hook(__FILE__, 'tes_create_tables');

// Enqueue styles
add_action('admin_enqueue_scripts', function () {
    wp_enqueue_style('tes-admin', TES_URL . 'assets/css/admin.css');
    wp_enqueue_script('chart-js', 'https://cdn.jsdelivr.net/npm/chart.js', [], null, true);
});
add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style('tes-front', TES_URL . 'assets/css/frontend.css');
    wp_enqueue_script('tes-front-js', TES_URL . 'assets/js/frontend.js', ['jquery'], null, true);

    wp_localize_script('tes-front-js', 'tes_ajax', [
        'ajax_url' => admin_url('admin-ajax.php')
    ]);
});



// AJAX: Load survey questions
add_action('wp_ajax_tes_load_questions', 'tes_load_questions');
add_action('wp_ajax_nopriv_tes_load_questions', 'tes_load_questions');

// AJAX: Load surveys by department
add_action('wp_ajax_tes_load_surveys_by_department', 'tes_load_surveys_by_department');
add_action('wp_ajax_nopriv_tes_load_surveys_by_department', 'tes_load_surveys_by_department');

// AJAX: Submit survey
add_action('wp_ajax_tes_submit_survey', 'tes_submit_survey');
add_action('wp_ajax_nopriv_tes_submit_survey', 'tes_submit_survey');

// AJAX: Add question
add_action('wp_ajax_tes_add_question', 'tes_add_question');

// AJAX: Student Search Autocomplete
add_action('wp_ajax_tes_student_search_autocomplete', 'tes_student_search_autocomplete');

// AJAX: Survey Search Autocomplete
add_action('wp_ajax_tes_survey_search_autocomplete', 'tes_survey_search_autocomplete');

// AJAX: Teacher Search Autocomplete
add_action('wp_ajax_tes_teacher_search_autocomplete', 'tes_teacher_search_autocomplete');

// AJAX: Question Search Autocomplete
add_action('wp_ajax_tes_question_search_autocomplete', 'tes_question_search_autocomplete');

// Database update: Ensure student_id column exists
add_action('init', 'tes_update_db_schema');
function tes_update_db_schema() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'tes_submissions';
    
    if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'")) {
        $column = $wpdb->get_results("SHOW COLUMNS FROM $table_name LIKE 'student_id'");
        if (empty($column)) {
            $wpdb->query("ALTER TABLE $table_name ADD COLUMN student_id bigint(20) NULL AFTER survey_id");
        }
    }

    $students_table = $wpdb->prefix . 'tes_students';
    if ($wpdb->get_var("SHOW TABLES LIKE '$students_table'")) {
        $new_cols = ['session', 'batch_name', 'phase', 'roll'];
        foreach ($new_cols as $col) {
            if (empty($wpdb->get_results("SHOW COLUMNS FROM $students_table LIKE '$col'"))) {
                $wpdb->query("ALTER TABLE $students_table ADD COLUMN $col VARCHAR(100) NULL");
            }
        }
    }
}

function tes_load_questions() {
    global $wpdb;

    $survey_id = intval($_POST['survey_id']);
    $questions = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}tes_questions WHERE survey_id = %d",
            $survey_id
        )
    );

    if ($questions) {
        wp_send_json_success($questions);
    } else {
        wp_send_json_success([]);
    }
}

function tes_load_surveys_by_department() {
    global $wpdb;

    // Check if department is provided
    if (!isset($_POST['department']) || empty($_POST['department'])) {
        wp_send_json_error('Department not specified');
    }

    $department = sanitize_text_field($_POST['department']);
    $student_name = isset($_POST['student_name']) ? sanitize_text_field($_POST['student_name']) : '';
    $student_id = isset($_POST['student_id']) ? intval($_POST['student_id']) : 0;

    // Get IDs of surveys already submitted by this student
    $submitted_survey_ids = [];
    if ($student_id > 0) {
        // Check by ID (primary) and Name (for legacy records without ID)
        $submitted_survey_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT survey_id FROM {$wpdb->prefix}tes_submissions WHERE student_id = %d OR (student_id IS NULL AND student_name = %s)",
            $student_id, $student_name
        ));
    } elseif (!empty($student_name)) {
        $submitted_survey_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT survey_id FROM {$wpdb->prefix}tes_submissions WHERE student_name = %s", $student_name
        ));
    }
    
    // Get surveys for this department
    $query = "
        SELECT s.id, s.title, t.name as teacher_name
        FROM {$wpdb->prefix}tes_surveys s
        INNER JOIN {$wpdb->prefix}tes_teachers t ON s.teacher_id = t.id
        WHERE t.department = %s
        AND EXISTS (SELECT 1 FROM {$wpdb->prefix}tes_questions WHERE survey_id = s.id)
    ";
    $params = [$department];

    // If we have submitted survey IDs, exclude them
    if (!empty($submitted_survey_ids)) {
        // Create placeholders for IN clause
        $placeholders = implode(',', array_fill(0, count($submitted_survey_ids), '%d'));
        $query .= " AND s.id NOT IN ($placeholders)";
        $params = array_merge($params, $submitted_survey_ids);
    }

    $query .= " ORDER BY t.name, s.id DESC";

    $surveys = $wpdb->get_results($wpdb->prepare($query, ...$params));

    // Always return success with data (empty array if no surveys)
    wp_send_json_success($surveys ? $surveys : []);
}

function tes_add_question() {
    global $wpdb;

    if (!wp_verify_nonce($_POST['nonce'], 'tes_add_question')) {
        wp_send_json_error('Security check failed.');
    }

    $survey_id = intval($_POST['survey_id']);
    $question_text = sanitize_text_field($_POST['question_text']);
    $options = array_map('sanitize_text_field', $_POST['options']);
    $options_str = implode(',', array_filter($options));

    if (!$survey_id || empty($question_text) || empty($options_str)) {
        wp_send_json_error('Please fill all fields.');
    }

    $result = $wpdb->insert(
        $wpdb->prefix . 'tes_questions',
        [
            'survey_id' => $survey_id,
            'question_text' => $question_text,
            'options' => $options_str
        ]
    );

    if ($result) {
        $new_id = $wpdb->insert_id;
        $survey_title = $wpdb->get_var($wpdb->prepare("SELECT title FROM {$wpdb->prefix}tes_surveys WHERE id = %d", $survey_id));
        wp_send_json_success([
            'id' => $new_id,
            'question_text' => $question_text,
            'options' => $options_str,
            'survey_title' => $survey_title
        ]);
    } else {
        wp_send_json_error('Failed to add question.');
    }
}

function tes_submit_survey() {
    global $wpdb;

    if (!wp_verify_nonce($_POST['nonce'], 'tes_submit_survey')) {
        wp_send_json_error('Security check failed.');
    }

    $survey_id = intval($_POST['survey_id']);
    $student_name = sanitize_text_field($_POST['student_name']);
    $student_id = isset($_POST['student_id']) ? intval($_POST['student_id']) : 0;
    $answers = isset($_POST['answers']) ? $_POST['answers'] : [];

    // Sanitize answers
    if (is_array($answers)) {
        foreach ($answers as $key => $value) {
            $answers[$key] = sanitize_textarea_field($value);
        }
    }

    if (!$survey_id || empty($student_name) || empty($answers)) {
        wp_send_json_error('Please fill all required fields.');
    }

    // Check if this student has already submitted this survey
    if ($student_id > 0) {
        $already_submitted = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}tes_submissions WHERE survey_id = %d AND student_id = %d",
            $survey_id,
            $student_id
        ));
    } else {
        $already_submitted = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}tes_submissions WHERE survey_id = %d AND student_name = %s",
            $survey_id,
            $student_name
        ));
    }

    if ($already_submitted > 0) {
        wp_send_json_error('You have already submitted this survey.');
    }

    $serialized_answers = serialize($answers);
    $result = $wpdb->insert(
        $wpdb->prefix . 'tes_submissions',
        [
            'survey_id' => $survey_id,
            'student_id' => $student_id > 0 ? $student_id : null,
            'student_name' => $student_name,
            'answers' => $serialized_answers
        ],
        [
            '%d',
            $student_id > 0 ? '%d' : 'NULL',
            '%s',
            '%s'
        ]
    );

    if ($result) {
        wp_send_json_success('Feedback submitted successfully.');
    } else {
        wp_send_json_error('Failed to submit feedback. Error: ' . $wpdb->last_error);
    }
}

function tes_student_search_autocomplete() {
    global $wpdb;
    $term = isset($_GET['term']) ? sanitize_text_field($_GET['term']) : '';
    
    if (empty($term)) {
        wp_send_json_success([]);
    }

    $like = '%' . $wpdb->esc_like($term) . '%';
    
    // Search for students by name, username, or department
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT student_name, username, department 
         FROM {$wpdb->prefix}tes_students 
         WHERE student_name LIKE %s OR username LIKE %s OR department LIKE %s
         LIMIT 10",
        $like, $like, $like
    ));

    $suggestions = [];
    foreach ($results as $row) {
        $suggestions[] = $row;
    }
    
    wp_send_json_success($suggestions);
}

function tes_question_search_autocomplete() {
    global $wpdb;
    $term = isset($_GET['term']) ? sanitize_text_field($_GET['term']) : '';
    
    if (empty($term)) {
        wp_send_json_success([]);
    }

    $like = '%' . $wpdb->esc_like($term) . '%';
    
    $questions_table = $wpdb->prefix . 'tes_questions';
    $surveys_table = $wpdb->prefix . 'tes_surveys';

    // Search for questions by text or survey title
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT q.id, q.question_text, s.title as survey_title
         FROM $questions_table q
         LEFT JOIN $surveys_table s ON q.survey_id = s.id
         WHERE q.question_text LIKE %s OR s.title LIKE %s
         LIMIT 10",
        $like, $like
    ));
    
    wp_send_json_success($results);
}

function tes_survey_search_autocomplete() {
    global $wpdb;
    $term = isset($_GET['term']) ? sanitize_text_field($_GET['term']) : '';
    
    if (empty($term)) {
        wp_send_json_success([]);
    }

    $like = '%' . $wpdb->esc_like($term) . '%';
    
    // Search for surveys by title
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT s.id, s.title, t.name as teacher_name
         FROM {$wpdb->prefix}tes_surveys s
         LEFT JOIN {$wpdb->prefix}tes_teachers t ON s.teacher_id = t.id
         WHERE s.title LIKE %s OR t.name LIKE %s
         LIMIT 10",
        $like, $like
    ));
    
    wp_send_json_success( $results );
}

function tes_teacher_search_autocomplete() {
    global $wpdb;
    $term = isset($_GET['term']) ? sanitize_text_field($_GET['term']) : '';
    
    if (empty($term)) {
        wp_send_json_success([]);
    }

    $like = '%' . $wpdb->esc_like($term) . '%';
    
    // Search for teachers by name or department
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT name, department 
         FROM {$wpdb->prefix}tes_teachers 
         WHERE name LIKE %s OR department LIKE %s
         LIMIT 10",
        $like, $like
    ));

    $suggestions = [];
    foreach ($results as $row) {
        $suggestions[] = $row;
    }
    
    wp_send_json_success($suggestions);
}
