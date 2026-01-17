<?php
if (!defined('ABSPATH')) exit;

function tes_teachers_page() {
    global $wpdb;

    $table = $wpdb->prefix . 'tes_teachers';

    // Add/Edit teacher
    if (isset($_POST['tes_save_teacher']) && !empty($_POST['teacher_name'])) {
        $teacher_name = sanitize_text_field($_POST['teacher_name']);
        $teacher_department = sanitize_text_field($_POST['teacher_department']);
        $teacher_id = !empty($_POST['teacher_id']) ? intval($_POST['teacher_id']) : null;

        // Handle new department
        if ($teacher_department === 'new_department') {
            $teacher_department = sanitize_text_field($_POST['new_department']);
            if (empty($teacher_department)) {
                echo '<div class="error notice"><p>Please enter a name for the new department.</p></div>';
                return;
            }
        } elseif ($teacher_department === 'edit_current' && $teacher_id) {
            // Editing department name - this will rename the department for ALL teachers in that department
            $new_dept_name = sanitize_text_field($_POST['edit_department']);
            if (empty($new_dept_name)) {
                echo '<div class="error notice"><p>Please enter a new department name.</p></div>';
                return;
            }

            $old_department = $edit_teacher->department;

            // Update all teachers in the old department to the new department name
            $wpdb->update(
                $table,
                ['department' => $new_dept_name],
                ['department' => $old_department]
            );

            // Update all students in the old department to the new department name
            $wpdb->update(
                $wpdb->prefix . 'tes_students',
                ['department' => $new_dept_name],
                ['department' => $old_department]
            );

            $teacher_department = $new_dept_name;
            echo '<div class="updated notice"><p>Department renamed successfully. All teachers in "' . esc_html($old_department) . '" have been moved to "' . esc_html($new_dept_name) . '".</p></div>';
        }

        // Check for duplicate teacher name in same department
        $existing_check = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE name = %s AND department = %s AND id != %d",
            $teacher_name,
            $teacher_department,
            $teacher_id ?: 0
        ));

        if ($existing_check > 0) {
            echo '<div class="error notice"><p>A teacher with this name already exists in the ' . esc_html($teacher_department) . ' department.</p></div>';
        } else {
            $data = [
                'name' => $teacher_name,
                'department' => $teacher_department
            ];

            if ($teacher_id) {
                // Update existing teacher
                $wpdb->update($table, $data, ['id' => $teacher_id]);
                echo '<div class="updated notice"><p>Teacher updated successfully.</p></div>';
            } else {
                // Add new teacher
                $wpdb->insert($table, $data);
                echo '<div class="updated notice"><p>Teacher added successfully.</p></div>';
            }
        }
    }

    // Delete teacher
    if (isset($_GET['delete'])) {
        if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'tes_delete_teacher')) {
            wp_die('Security check failed');
        }
        $wpdb->delete($table, ['id' => intval($_GET['delete'])]);
        echo '<div class="updated notice"><p>Teacher deleted successfully.</p></div>';
    }

    // Handle department operations
    if (isset($_POST['tes_rename_department']) && !empty($_POST['old_department']) && !empty($_POST['new_department_name'])) {
        $old_dept = sanitize_text_field($_POST['old_department']);
        $new_dept = sanitize_text_field($_POST['new_department_name']);

        if ($old_dept !== $new_dept) {
            // Check if new department name already exists
            $existing_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $table WHERE department = %s",
                $new_dept
            ));

            if ($existing_count > 0) {
                echo '<div class="error notice"><p>A department with the name "' . esc_html($new_dept) . '" already exists.</p></div>';
            } else {
                // Rename department for all teachers
                $updated = $wpdb->update(
                    $table,
                    ['department' => $new_dept],
                    ['department' => $old_dept]
                );

                // Rename department for all students
                $wpdb->update(
                    $wpdb->prefix . 'tes_students',
                    ['department' => $new_dept],
                    ['department' => $old_dept]
                );

                if ($updated !== false) {
                    echo '<div class="updated notice"><p>Department renamed successfully from "' . esc_html($old_dept) . '" to "' . esc_html($new_dept) . '".</p></div>';
                } else {
                    echo '<div class="error notice"><p>Failed to rename department.</p></div>';
                }
            }
        }
    }

    if (isset($_GET['delete_department'])) {
        $dept_to_delete = sanitize_text_field($_GET['delete_department']);

        // Check if department has teachers
        $teacher_count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE department = %s",
            $dept_to_delete
        ));

        if ($teacher_count > 0) {
            echo '<div class="error notice"><p>Cannot delete department "' . esc_html($dept_to_delete) . '". It still has ' . $teacher_count . ' teacher(s). Please reassign or remove all teachers first.</p></div>';
        } else {
            // Department is empty, but since it's just a string, there's nothing to delete
            // It will automatically disappear from dropdowns
            echo '<div class="updated notice"><p>Department "' . esc_html($dept_to_delete) . '" is already empty and will no longer appear in dropdowns.</p></div>';
        }
    }

    // Handle Search
    $search_term = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
    $sql = "SELECT * FROM $table";

    if (!empty($search_term)) {
        $like = '%' . $wpdb->esc_like($search_term) . '%';
        $sql .= $wpdb->prepare(" WHERE name LIKE %s OR department LIKE %s", $like, $like);
    }
    
    $sql .= " ORDER BY name ASC";
    $teachers = $wpdb->get_results($sql);


    // Get unique departments for dropdown
    $departments = $wpdb->get_col("
        SELECT DISTINCT department FROM (
            SELECT department FROM $table WHERE department != ''
            UNION
            SELECT department FROM {$wpdb->prefix}tes_students WHERE department != ''
        ) AS combined_departments ORDER BY department
    ");

    // Get teacher for editing
    $edit_teacher = null;
    if (isset($_GET['edit'])) {
        $edit_teacher = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", intval($_GET['edit'])));
    }
    ?>

    <div class="wrap">
        <h1><?php echo $edit_teacher ? 'Edit' : 'Add'; ?> Teacher</h1>

        <form method="post" style="margin-bottom:20px;">
            <?php if ($edit_teacher): ?>
                <input type="hidden" name="teacher_id" value="<?php echo esc_attr($edit_teacher->id); ?>">
            <?php endif; ?>

            <input type="text"
                   name="teacher_name"
                   placeholder="Teacher Name"
                   value="<?php echo $edit_teacher ? esc_attr($edit_teacher->name) : ''; ?>"
                   required
                   style="margin-right:10px; padding: 8px; border: 1px solid #ddd; border-radius: 4px;">

            <select name="teacher_department"
                    id="teacher_department_select"
                    required
                    style="margin-right:10px; padding: 8px; border: 1px solid #ddd; border-radius: 4px; min-width: 150px;">
                <option value="">Select Department</option>
                <?php foreach ($departments as $dept): ?>
                    <option value="<?php echo esc_attr($dept); ?>"
                        <?php selected($edit_teacher ? $edit_teacher->department : '', $dept); ?>>
                        <?php echo esc_html($dept); ?>
                    </option>
                <?php endforeach; ?>
                <option value="new_department">+ Add New Department</option>
                <?php if ($edit_teacher): ?>
                    <option value="edit_current">Edit Current Department</option>
                <?php endif; ?>
            </select>

            <input type="text"
                   name="new_department"
                   id="new_department_input"
                   placeholder="Enter new department name"
                   style="margin-right:10px; padding: 8px; border: 1px solid #ddd; border-radius: 4px; display: none;">

            <input type="text"
                   name="edit_department"
                   id="edit_department_input"
                   placeholder="Edit department name"
                   value="<?php echo $edit_teacher ? esc_attr($edit_teacher->department) : ''; ?>"
                   style="margin-right:10px; padding: 8px; border: 1px solid #ddd; border-radius: 4px; display: none;">

            <button type="submit"
                    name="tes_save_teacher"
                    class="button button-primary">
                <?php echo $edit_teacher ? 'Update' : 'Add'; ?> Teacher
            </button>

            <?php if ($edit_teacher): ?>
                <a href="?page=tes-teachers" class="button">Cancel</a>
            <?php endif; ?>
        </form>

        <form method="get" style="margin-bottom: 15px;">
            <input type="hidden" name="page" value="tes-teachers">
            <div style="position: relative; display: inline-block; width: 300px;">
                <input type="text" name="s" id="tes_teacher_search_input" value="<?php echo esc_attr($search_term); ?>" placeholder="Search by Name or Department" style="width: 100%;" autocomplete="off">
                <div id="tes_teacher_search_suggestions" style="display:none; position: absolute; top: 100%; left: 0; right: 0; background: #fff; border: 1px solid #ccd0d4; z-index: 1000; max-height: 300px; overflow-y: auto; box-shadow: 0 4px 5px rgba(0,0,0,0.1);"></div>
            </div>
            <button type="submit" class="button button-secondary">Search</button>
            <?php if (!empty($search_term)): ?>
                <a href="<?php echo admin_url('admin.php?page=tes-teachers'); ?>" class="button">Reset</a>
            <?php endif; ?>
        </form>

        <h2>All Teachers</h2>

        <table class="widefat striped">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Teacher Name</th>
                    <th>Department</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($teachers): foreach ($teachers as $t): ?>
                    <tr>
                        <td><?php echo esc_html($t->id); ?></td>
                        <td><?php echo esc_html($t->name); ?></td>
                        <td><?php echo esc_html($t->department); ?></td>
                        <td>
                            <a class="button button-secondary"
                               href="?page=tes-teachers&edit=<?php echo $t->id; ?>"
                               style="margin-right: 5px;">
                               Edit
                            </a>
                            <a class="button button-secondary"
                               href="<?php echo wp_nonce_url('?page=tes-teachers&delete=' . $t->id, 'tes_delete_teacher'); ?>"
                               onclick="return confirm('Are you sure you want to delete this teacher?');">
                               Delete
                            </a>
                        </td>
                    </tr>
                <?php endforeach; else: ?>
                    <tr><td colspan="4">No teachers found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="wrap" style="margin-top: 30px;">
        <h2>Manage Departments</h2>

        <?php
        // Get department statistics
        $dept_stats = $wpdb->get_results("
            SELECT department, COUNT(*) as teacher_count
            FROM $table
            WHERE department != ''
            GROUP BY department
            ORDER BY department
        ");
        ?>

        <?php if ($dept_stats): ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Department Name</th>
                        <th>Number of Teachers</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dept_stats as $stat): ?>
                        <tr>
                            <td><?php echo esc_html($stat->department); ?></td>
                            <td><?php echo esc_html($stat->teacher_count); ?></td>
                            <td>
                                <button type="button" class="button button-secondary rename-dept-btn"
                                        data-dept="<?php echo esc_attr($stat->department); ?>"
                                        style="margin-right: 5px;">
                                    Rename
                                </button>
                                <?php if ($stat->teacher_count == 0): ?>
                                    <a class="button button-secondary"
                                       href="?page=tes-teachers&delete_department=<?php echo urlencode($stat->department); ?>"
                                       onclick="return confirm('Are you sure you want to delete this empty department?');">
                                       Delete
                                    </a>
                                <?php else: ?>
                                    <span style="color: #999;">Delete (reassign teachers first)</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p>No departments found.</p>
        <?php endif; ?>
    </div>

    <!-- Rename Department Modal -->
    <div id="rename-dept-modal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000;">
        <div style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); background: white; padding: 20px; border-radius: 8px; box-shadow: 0 4px 20px rgba(0,0,0,0.3); min-width: 400px;">
            <h3>Rename Department</h3>
            <form method="post">
                <input type="hidden" name="old_department" id="old_dept_input">
                <p>
                    <label>Current Name: <span id="current-dept-name"></span></label>
                </p>
                <p>
                    <label for="new_dept_name">New Department Name:</label><br>
                    <input type="text" name="new_department_name" id="new_dept_name" required style="width: 100%; padding: 8px; margin-top: 5px;">
                </p>
                <p style="margin-top: 15px;">
                    <button type="submit" name="tes_rename_department" class="button button-primary">Rename Department</button>
                    <button type="button" id="cancel-rename" class="button">Cancel</button>
                </p>
            </form>
        </div>
    </div>

    <style>
        .tes-suggestion-item {
            padding: 8px 10px;
            cursor: pointer;
            border-bottom: 1px solid #f0f0f0;
            font-size: 13px;
        }
        .tes-suggestion-item:hover {
            background-color: #f0f0f1;
            color: #2271b1;
        }
        .tes-suggestion-item:last-child {
            border-bottom: none;
        }
    </style>
    <script type="text/javascript">
        jQuery(document).ready(function($) {
            function updateDepartmentInputs() {
                var selectedValue = $('select[name="teacher_department"]').val();
                var newDeptInput = $('#new_department_input');
                var editDeptInput = $('#edit_department_input');

                // Hide all inputs first
                newDeptInput.hide().removeAttr('required');
                editDeptInput.hide().removeAttr('required');

                if (selectedValue === 'new_department') {
                    newDeptInput.show().attr('required', true);
                } else if (selectedValue === 'edit_current') {
                    editDeptInput.show().attr('required', true);
                }
            }

            $('select[name="teacher_department"]').on('change', updateDepartmentInputs);

            // Initialize on page load
            updateDepartmentInputs();

            // Handle form submission to ensure required fields are filled
            $('form').on('submit', function(e) {
                var deptSelect = $('select[name="teacher_department"]');
                var newDeptInput = $('#new_department_input');
                var editDeptInput = $('#edit_department_input');

                if (deptSelect.val() === 'new_department' && newDeptInput.val().trim() === '') {
                    alert('Please enter a name for the new department.');
                    newDeptInput.focus();
                    e.preventDefault();
                    return false;
                }

                if (deptSelect.val() === 'edit_current' && editDeptInput.val().trim() === '') {
                    alert('Please enter a new name for the department.');
                    editDeptInput.focus();
                    e.preventDefault();
                    return false;
                }
            });

            // Handle rename department modal
            $('.rename-dept-btn').on('click', function() {
                var deptName = $(this).data('dept');
                $('#old_dept_input').val(deptName);
                $('#current-dept-name').text(deptName);
                $('#new_dept_name').val(deptName);
                $('#rename-dept-modal').show();
            });

            $('#cancel-rename').on('click', function() {
                $('#rename-dept-modal').hide();
            });

            // Close modal when clicking outside
            $('#rename-dept-modal').on('click', function(e) {
                if (e.target === this) {
                    $(this).hide();
                }
            });

            // Teacher search autocomplete
            var searchInput = $('#tes_teacher_search_input');
            var suggestionsBox = $('#tes_teacher_search_suggestions');
            var timer;

            searchInput.on('input', function() {
                var term = $(this).val();
                clearTimeout(timer);
                
                if (term.length < 1) {
                    suggestionsBox.hide().empty();
                    return;
                }

                timer = setTimeout(function() {
                    $.ajax({
                        url: ajaxurl,
                        data: {
                            action: 'tes_teacher_search_autocomplete',
                            term: term
                        },
                        success: function(response) {
                            suggestionsBox.empty();
                            if (response.success && response.data.length > 0) {
                                $.each(response.data, function(i, item) {
                                    var escapedName = $('<div>').text(item.name).html();
                                    var escapedDept = $('<div>').text(item.department).html();

                                    var $itemDiv = $('<div class="tes-suggestion-item"></div>');
                                    $itemDiv.attr('data-value', item.name);
                                    $itemDiv.html('<strong>' + escapedName + '</strong><br><span style="color:#666; font-size:12px;">' + escapedDept + '</span>');
                                    
                                    suggestionsBox.append($itemDiv);
                                });
                                suggestionsBox.show();
                            } else {
                                suggestionsBox.hide();
                            }
                        }
                    });
                }, 300);
            });

            $(document).on('click', '#tes_teacher_search_suggestions .tes-suggestion-item', function() {
                var value = $(this).data('value');
                searchInput.val(value);
                suggestionsBox.hide();
                searchInput.closest('form').submit();
            });

            $(document).on('click', function(e) {
                if (!$(e.target).closest('#tes_teacher_search_input').length && !$(e.target).closest('#tes_teacher_search_suggestions').length) {
                    suggestionsBox.hide();
                }
            });
        });
    </script>

<?php
}
