<?php

if (!defined('ABSPATH')) {
    exit;
}

function nslc_render_admin_page() {
    if (!current_user_can('manage_options')) {
        return;
    }

    $openai_key = get_option('nslc_openai_api_key', '');
    $moz_key    = get_option('nslc_moz_api_key', '');
    $moz_secret = get_option('nslc_moz_secret_key', '');

    ?>
    <style>
        /* Main container styling for responsiveness */
        .wrap {
            max-width: 100%;
            box-sizing: border-box;
            padding: 0 20px;
            width: 100%;
            transition: padding 0.3s ease;
        }
        
        /* Form table consistent with other sections */
        .form-table {
            background: #f1f1f1;
            margin: 20px 0;
            padding: 20px;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
            transition: margin-left 0.3s ease, width 0.3s ease, padding 0.3s ease;
        }
        
        /* Align results and analysis containers */
        #nslc-results-container,
        #nslc-last-analysed-container,
        .nslc-analysis-section {
            margin: 20px 0;
            padding: 20px;
            background: #f1f1f1;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-sizing: border-box;
            width: 100%;
            max-width: 100%;
            transition: margin-left 0.3s ease, width 0.3s ease, padding 0.3s ease;
        }
        
        /* H3 and table cells in last-analysed container - follow wrap shift behavior */
        #nslc-last-analysed-container h3 {
            margin-left: 0;
            transition: margin-left 0.3s ease;
        }
        
        #nslc-last-analysed-container table tbody tr td {
            padding: 10px;
            transition: padding 0.3s ease;
        }
        
        #nslc-results-container table {
            width: 100%;
            max-width: 100%;
            word-wrap: break-word;
            box-sizing: border-box;
        }
        
        #nslc-results-container table th {
            background: #f1f1f1;
            border-bottom: 2px solid #ddd;
            padding: 8px;
            text-align: left;
            font-weight: bold;
        }
        
        #nslc-results-container table td {
            padding: 10px;
            border-bottom: 1px solid #eee;
            background: #f1f1f1;
        }
        
        /* Rationale column hover effect */
        #nslc-results-container table td span[title] {
            border-bottom: 1px dotted #0073aa;
            cursor: help;
            transition: none;
        }
        
        #nslc-results-container table td span[title]:hover {
            background-color: #e8f1ff;
            color: #0073aa;
            border-bottom: 1px solid #0073aa;
        }
        
        @media (max-width: 1400px) {
            #nslc-results-container table {
                font-size: 12px;
            }
            #nslc-results-container table th,
            #nslc-results-container table td {
                padding: 6px 4px !important;
            }
        }
        
        @media (max-width: 900px) {
            #nslc-results-container table {
                font-size: 11px;
                display: block;
                overflow-x: auto;
            }
            #nslc-results-container table th,
            #nslc-results-container table td {
                padding: 4px 2px !important;
            }
        }
        
        /* ============================================================
           SIDEBAR COLLAPSE HANDLING (body.folded)
           ============================================================ */
        
        /* .wrap resets when sidebar collapses */
        body.folded .wrap {
            padding: 0 20px;
        }
        
        /* All full-width containers reset margins and widths */
        body.folded #nslc-results-container,
        body.folded #nslc-last-analysed-container,
        body.folded .nslc-analysis-section,
        body.folded .form-table {
            margin-left: 0;
            margin-right: 0;
            width: 100%;
            max-width: 100%;
        }
        
        /* Date range picker reflow on sidebar collapse */
        body.folded #nslc-date-range-picker {
            width: 100%;
            max-width: 100%;
            margin-left: 0;
            flex-direction: row;
            gap: 15px;
        }
        
        
        /* Calendar containers maintain sizing on collapse */
        body.folded .nslc-calendar {
            min-width: 250px;
            flex: 0 0 auto;
        }
        
        body.folded #nslc-calendar-start,
        body.folded #nslc-calendar-end {
            width: auto;
            background: #f1f1f1;
            border: 1px solid #ddd;
            border-radius: 4px;
            padding: 10px;
        }
        
        /* Modal stays centered regardless of sidebar state */
        body.folded #nslc-confirm-modal {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            z-index: 10000;
            justify-content: center;
            align-items: center;
        }
        
        body.folded #nslc-confirm-modal > div {
            background: #f1f1f1;
            padding: 30px;
            border-radius: 8px;
            max-width: 500px;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 4px 20px rgba(0,0,0,0.3);
        }
        
        /* Settings drawer maintains fixed positioning */
        body.folded #nslc-settings-drawer {
            position: fixed;
            right: -350px;
            top: 0;
            width: 350px;
            height: 100vh;
            z-index: 9999;
            background: #f1f1f1;
            box-shadow: -2px 0 10px rgba(0,0,0,0.1);
            overflow-y: auto;
            transition: right 0.3s ease;
        }
        
        body.folded #nslc-settings-drawer.active {
            right: 0;
        }
        
        /* Button spacing consistent on collapse */
        body.folded #nslc-analyze-btn,
        body.folded button.button-primary {
            width: auto;
            min-width: 100px;
        }
        
        /* Progress container adjusts on collapse */
        body.folded #nslc-progress-container {
            margin: 20px 0 20px 0;
            padding: 15px;
            background: #f9f9f9;
            border: 1px solid #ddd;
            border-radius: 5px;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }
        
        /* ============================================================
           REPORT TABLE STYLING - RESPONSIVE
           ============================================================ */
        
        /* Table containers in reports */
        #nslc-last-analysed-container table,
        #nslc-results-container table {
            width: 100%;
            max-width: 100%;
            border-collapse: collapse;
            box-sizing: border-box;
        }
        
        /* Ensure bucket containers scale properly */
        .wrap div[style*="border-left: 4px"] {
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }
        
        /* Table cells responsive at mobile breakpoints */
        @media (max-width: 900px) {
            #nslc-results-container table td,
            #nslc-results-container table th {
                padding: 6px 4px !important;
                font-size: 11px;
            }
        }
        
        @media (max-width: 768px) {
            #nslc-results-container table {
                display: block;
                overflow-x: auto;
            }
            
            #nslc-results-container table td,
            #nslc-results-container table th {
                padding: 4px 2px !important;
                font-size: 10px;
            }
        }
        
    </style>
    <div class="wrap">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h1>N-seq Link Analysis</h1>
            <button type="button" id="nslc-settings-toggle" class="button button-secondary" style="background: #0073aa; color: white; border: none; padding: 8px 16px; border-radius: 4px; cursor: pointer;">
                ⚙️ Settings
            </button>
        </div>

        <!-- Settings Drawer -->
        <div id="nslc-settings-drawer" style="position: fixed; right: -350px; top: 0; width: 350px; height: 100vh; background: #f1f1f1; box-shadow: -2px 0 10px rgba(0,0,0,0.1); z-index: 9999; transition: right 0.3s ease; overflow-y: auto;">
            <div style="padding: 20px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                    <h3 style="margin: 0;">API Credentials</h3>
                    <button type="button" id="nslc-settings-close" style="background: none; border: none; font-size: 24px; cursor: pointer; color: #666;">×</button>
                </div>

                <form id="nslc-settings-form" style="display: flex; flex-direction: column; gap: 15px;">
                    <?php wp_nonce_field('nslc_save_settings', 'nslc_nonce'); ?>
                    <input type="hidden" name="action" value="nslc_save_settings_ajax">

                    <div>
                        <label for="nslc_openai_api_key" style="display: block; font-weight: bold; margin-bottom: 5px;">OpenAI API Key</label>
                        <input type="password"
                               name="nslc_openai_api_key"
                               id="nslc_openai_api_key"
                               value="<?php echo esc_attr($openai_key); ?>"
                               style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px; box-sizing: border-box; background: #fff;" />
                        <small style="color: #666;">Required for relevance scoring</small>
                    </div>

                    <div>
                        <label for="nslc_moz_api_key" style="display: block; font-weight: bold; margin-bottom: 5px;">Moz Access ID</label>
                        <input type="password"
                               name="nslc_moz_api_key"
                               id="nslc_moz_api_key"
                               value="<?php echo esc_attr($moz_key); ?>"
                               style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px; box-sizing: border-box; background: #fff;" />
                        <small style="color: #666;">Optional for DA/Spam Score</small>
                    </div>

                    <div>
                        <label for="nslc_moz_secret_key" style="display: block; font-weight: bold; margin-bottom: 5px;">Moz Secret Key</label>
                        <input type="password"
                               name="nslc_moz_secret_key"
                               id="nslc_moz_secret_key"
                               value="<?php echo esc_attr($moz_secret); ?>"
                               style="width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px; box-sizing: border-box; background: #fff;" />
                        <small style="color: #666;">Optional for DA/Spam Score</small>
                    </div>

                    <button type="submit" class="button button-primary" style="width: 100%; background: #0073aa; border-color: #0073aa; color: white; padding: 10px; cursor: pointer; border-radius: 4px;">
                        Save Settings
                    </button>
                    <p id="nslc-settings-message" style="text-align: center; margin: 0; display: none; padding: 8px; border-radius: 4px;"></p>

                    <hr style="margin: 20px 0; border: none; border-top: 1px solid #ddd;" />

                    <h4 style="margin-top: 0; margin-bottom: 15px;">Auto-Analysis Scheduler</h4>
                    
                    <div>
                        <label style="display: block; font-weight: bold; margin-bottom: 10px;">Schedule Frequency</label>
                        <div style="display: flex; flex-direction: column; gap: 8px;">
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="radio" name="nslc_schedule_frequency" value="none" checked /> 
                                <span>Disabled</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="radio" name="nslc_schedule_frequency" value="weekly" /> 
                                <span>Every 7 days</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="radio" name="nslc_schedule_frequency" value="biweekly" /> 
                                <span>Every 15 days</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="radio" name="nslc_schedule_frequency" value="monthly" /> 
                                <span>Every 30 days</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="radio" name="nslc_schedule_frequency" value="quarterly" /> 
                                <span>Every 90 days</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                <input type="radio" name="nslc_schedule_frequency" value="custom" /> 
                                <span>Custom:</span>
                                <input type="number" id="nslc_schedule_custom_days" name="nslc_schedule_custom_days" value="7" min="1" max="365" style="width: 50px; padding: 4px; border: 1px solid #ddd; border-radius: 3px;" />
                                <span>days</span>
                            </label>
                        </div>
                    </div>

                    <div id="nslc-schedule-info" style="display: none; padding: 10px; background: #e8f4f8; border-radius: 4px; font-size: 13px; margin-top: 10px; color: #333;">
                        <strong>Next scheduled run:</strong> <span id="nslc-next-run-time">Not scheduled</span><br/>
                        <button type="button" id="nslc-run-now" class="button button-small" style="margin-top: 8px; padding: 4px 8px; font-size: 12px;">Run Now</button>
                    </div>

                    <button type="button" id="nslc-save-scheduler" class="button button-primary" style="width: 100%; background: #0073aa; border-color: #0073aa; color: white; padding: 10px; cursor: pointer; border-radius: 4px; margin-top: 10px; display: none;">
                        Update Schedule
                    </button>
                </form>
            </div>
        </div>

        <!-- Overlay -->
        <div id="nslc-settings-overlay" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0); z-index: 9998; transition: background 0.3s ease; display: none; pointer-events: none;"></div>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            const toggle = document.getElementById('nslc-settings-toggle');
            const drawer = document.getElementById('nslc-settings-drawer');
            const overlay = document.getElementById('nslc-settings-overlay');
            const close = document.getElementById('nslc-settings-close');
            const form = document.getElementById('nslc-settings-form');
            const message = document.getElementById('nslc-settings-message');

            function openDrawer() {
                drawer.style.right = '0';
                overlay.style.display = 'block';
                overlay.style.background = 'rgba(0,0,0,0.5)';
                overlay.style.pointerEvents = 'auto';
            }

            function closeDrawer() {
                drawer.style.right = '-350px';
                overlay.style.background = 'rgba(0,0,0,0)';
                overlay.style.pointerEvents = 'none';
                setTimeout(() => overlay.style.display = 'none', 300);
            }

            toggle.addEventListener('click', openDrawer);
            close.addEventListener('click', closeDrawer);
            overlay.addEventListener('click', closeDrawer);

            form.addEventListener('submit', function(e) {
                e.preventDefault();
                
                const formData = new FormData(form);
                
                fetch('<?php echo esc_url(admin_url('admin-ajax.php')); ?>', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        message.textContent = '✓ Settings saved successfully';
                        message.style.background = '#d4edda';
                        message.style.color = '#155724';
                        message.style.display = 'block';
                        setTimeout(() => {
                            message.style.display = 'none';
                        }, 3000);
                    } else {
                        message.textContent = '✗ Error saving settings';
                        message.style.background = '#f8d7da';
                        message.style.color = '#721c24';
                        message.style.display = 'block';
                    }
                })
                .catch(error => {
                    message.textContent = '✗ Error: ' + error.message;
                    message.style.background = '#f8d7da';
                    message.style.color = '#721c24';
                    message.style.display = 'block';
                });
            });

            // Scheduler controls
            const scheduleFreqRadios = document.querySelectorAll('input[name="nslc_schedule_frequency"]');
            const scheduleInfo = document.getElementById('nslc-schedule-info');
            const nextRunTime = document.getElementById('nslc-next-run-time');
            const saveSchedulerBtn = document.getElementById('nslc-save-scheduler');
            const runNowBtn = document.getElementById('nslc-run-now');

            function updateScheduleInfo() {
                const selected = document.querySelector('input[name="nslc_schedule_frequency"]:checked').value;
                const customDaysInput = document.getElementById('nslc_schedule_custom_days');
                
                if (selected === 'none') {
                    scheduleInfo.style.display = 'none';
                    saveSchedulerBtn.style.display = 'none';
                } else {
                    scheduleInfo.style.display = 'block';
                    saveSchedulerBtn.style.display = 'block';
                    
                    // Calculate next run time
                    const daysMap = {
                        'weekly': 7,
                        'biweekly': 15,
                        'monthly': 30,
                        'quarterly': 90
                    };
                    
                    const lastRun = new Date(<?php echo json_encode(get_option('nslc_scheduler_last_run', current_time('mysql'))); ?>);
                    let days = daysMap[selected] || 7;
                    
                    // Use custom days if selected
                    if (selected === 'custom') {
                        const customDays = parseInt(customDaysInput.value) || 7;
                        days = customDays;
                        // Enable the custom days input
                        customDaysInput.disabled = false;
                        customDaysInput.style.opacity = '1';
                    } else {
                        // Disable the custom days input for other options
                        customDaysInput.disabled = true;
                        customDaysInput.style.opacity = '0.5';
                    }
                    
                    const nextRun = new Date(lastRun.getTime() + days * 24 * 60 * 60 * 1000);
                    nextRunTime.textContent = nextRun.toLocaleDateString() + ' ' + nextRun.toLocaleTimeString();
                }
            }

            scheduleFreqRadios.forEach(radio => {
                radio.addEventListener('change', updateScheduleInfo);
            });

            saveSchedulerBtn.addEventListener('click', function() {
                const frequency = document.querySelector('input[name="nslc_schedule_frequency"]:checked').value;
                const customDays = frequency === 'custom' ? (document.getElementById('nslc_schedule_custom_days').value || '7') : '';
                
                fetch('<?php echo esc_url(admin_url('admin-ajax.php')); ?>', {
                    method: 'POST',
                    body: new URLSearchParams({
                        action: 'nslc_save_scheduler',
                        frequency: frequency,
                        custom_days: customDays,
                        nonce: '<?php echo esc_attr(wp_create_nonce('nslc_save_scheduler')); ?>'
                    })
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        message.textContent = '✓ Schedule updated';
                        message.style.background = '#d4edda';
                        message.style.color = '#155724';
                        message.style.display = 'block';
                        updateScheduleInfo();
                    } else {
                        message.textContent = '✗ Error updating schedule';
                        message.style.background = '#f8d7da';
                        message.style.color = '#721c24';
                        message.style.display = 'block';
                    }
                });
            });

            runNowBtn.addEventListener('click', function() {
                if (confirm('Run analysis for all posts now?')) {
                    // Create a form to run analysis for all posts
                    const analysisForm = document.getElementById('nslc-analysis-form');
                    
                    // Clear all filters to include all posts
                    const authorSelect = document.getElementById('nslc_author_id');
                    const dateFromInput = document.getElementById('nslc-date-from');
                    const dateToInput = document.getElementById('nslc-date-to');
                    const selectAllBtn = document.getElementById('nslc-select-all-filtered');
                    
                    if (authorSelect) authorSelect.value = '';
                    if (dateFromInput) dateFromInput.value = '';
                    if (dateToInput) dateToInput.value = '';
                    
                    // Make sure all posts are selected
                    if (selectAllBtn) {
                        selectAllBtn.checked = true;
                        selectAllBtn.dispatchEvent(new Event('change'));
                    }
                    
                    // Trigger form submit
                    analysisForm.dispatchEvent(new Event('submit'));
                }
            });

            updateScheduleInfo(); // Initial load
        });
        </script>

        <hr />

        <!-- ANALYSIS FORM (AJAX-based) -->
        <h2>Select Posts for Analysis</h2>
        <form id="nslc-analysis-form" method="post">
            <?php wp_nonce_field('nslc_run_analysis', 'nslc_analyze_nonce'); ?>

            <?php nslc_render_post_filters(); ?>

            <p style="display:flex; align-items:center; gap:16px;">
                <button type="submit" id="nslc-analyze-btn" class="button button-primary">
                    Analyse <span id="nslc-selected-urls-count">0</span> Posts
                </button>
                <label style="font-size:13px; color:#555;" title="Normally, pages crawled in the last 7 days, OpenAI answers for an identical prompt, and Moz data under 30 days old are reused.">
                    <input type="checkbox" name="nslc_force_refresh" value="1"> Ignore cached results (re-crawl, re-score, re-fetch Moz)
                </label>
            </p>
        </form>

        <!-- Confirmation Modal -->
        <div id="nslc-confirm-modal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.7); z-index:10000; justify-content:center; align-items:center;">
            <div style="background:#f1f1f1; padding:30px; border-radius:8px; max-width:500px; box-shadow:0 4px 20px rgba(0,0,0,0.3); text-align:center;">
                <h3 style="margin-top:0; color:#333;">Confirm Analysis</h3>
                <p id="nslc-confirm-message" style="font-size:16px; color:#555; margin: 20px 0;">
                    Send <strong id="nslc-confirm-count">0</strong> outbound link(s) to OpenAI and Moz APIs for analysis?
                </p>
                <p style="color:#999; font-size:13px; margin-bottom:20px;">This will extract links, score relevance, and retrieve domain metrics.</p>
                <div style="display:flex; gap:10px; justify-content:center;">
                    <button id="nslc-confirm-yes" class="button button-primary" style="padding:10px 20px;">
                        Yes, Analyze
                    </button>
                    <button id="nslc-confirm-cancel" class="button" style="padding:10px 20px;">
                        Cancel
                    </button>
                </div>
            </div>
        </div>

        <script>
        document.addEventListener('DOMContentLoaded', function() {
            const form = document.getElementById('nslc-analysis-form');
            const modal = document.getElementById('nslc-confirm-modal');
            const confirmBtn = document.getElementById('nslc-confirm-yes');
            const cancelBtn = document.getElementById('nslc-confirm-cancel');
            const confirmCount = document.getElementById('nslc-confirm-count');
            const analyzeBtn = document.getElementById('nslc-analyze-btn');
            const ajaxUrl = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';
            const previewNonce = '<?php echo esc_attr(wp_create_nonce('nslc_preview_link_count')); ?>';

            function closeModal() {
                modal.style.display = 'none';
                analyzeBtn.disabled = false;
            }

            form.addEventListener('submit', function(e) {
                e.preventDefault();

                // Get current selection count from UI
                const postCount = document.getElementById('nslc-selected-urls-count')?.textContent || '0';
                const count = parseInt(postCount, 10) || 0;

                // Validate - must have at least one post selected
                if (count === 0) {
                    alert('Please select at least one post to analyze.');
                    analyzeBtn.disabled = false;
                    return;
                }

                analyzeBtn.disabled = true;

                const previewData = new FormData(form);
                previewData.append('action', 'nslc_preview_link_count');
                previewData.append('nonce', previewNonce);

                fetch(ajaxUrl, {
                    method: 'POST',
                    body: previewData
                })
                .then(response => response.json())
                .then(data => {
                    if (!data.success) {
                        const message = (data.data && data.data.message) || data.message || 'Unable to count outbound links.';
                        throw new Error(message);
                    }

                    const payload = data.data || {};
                    const links = parseInt(payload.link_count, 10) || 0;
                    if (links <= 0) {
                        throw new Error('No outbound links found for the selected posts.');
                    }

                    confirmCount.textContent = links;
                    modal.style.display = 'flex';

                    confirmBtn.onclick = function(event) {
                        event.preventDefault();
                        modal.style.display = 'none';
                        nslc_run_analysis(form);
                    };

                    cancelBtn.onclick = function(event) {
                        event.preventDefault();
                        closeModal();
                    };
                })
                .catch(error => {
                    alert(error.message || 'Unable to count outbound links. Please try again.');
                    analyzeBtn.disabled = false;
                });
            });

            // Close modal on outside click
            modal.addEventListener('click', function(e) {
                if (e.target === modal) {
                    closeModal();
                }
            });
        });
        
        /* ---------------------------------------------------------------
         * Step-by-step analysis runner (server side: includes/job-runner.php)
         * start → repeated step requests → done. The table and progress
         * update after every step; a refresh resumes a running job.
         * ------------------------------------------------------------- */
        const NSLC_AJAX = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';
        const NSLC_JOB_NONCE = '<?php echo esc_attr(wp_create_nonce('nslc_job')); ?>';
        const nslcJob = { running: false, cancelled: false, logOffset: 0, lastTable: '', failures: 0 };

        function nslc_post(params) {
            const body = params instanceof FormData ? params : new URLSearchParams(params);
            return fetch(NSLC_AJAX, { method: 'POST', body: body, credentials: 'same-origin' })
                .then(r => {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                });
        }

        function nslc_fmt_time(secs) {
            const m = Math.floor(secs / 60), s = secs % 60;
            return m + 'm ' + String(s).padStart(2, '0') + 's';
        }

        function nslc_append_log(lines) {
            if (!lines || !lines.length) return;
            const out = document.getElementById('nslc-progress-output');
            const atBottom = out.scrollTop + out.clientHeight >= out.scrollHeight - 20;
            out.textContent += (out.textContent ? '\n' : '') + lines.join('\n');
            if (atBottom) out.scrollTop = out.scrollHeight;
        }

        function nslc_apply_payload(data) {
            if (data.log_offset !== undefined) {
                nslc_append_log(data.log);
                nslcJob.logOffset = data.log_offset;
            }
            if (data.table_html !== undefined && data.table_html !== nslcJob.lastTable) {
                nslcJob.lastTable = data.table_html;
                const res = document.getElementById('nslc-results-container');
                const y = window.scrollY;
                res.innerHTML = data.table_html;
                window.scrollTo(0, y); // keep the reader's position while rows update
            }
            if (data.last_analysed !== undefined) {
                document.getElementById('nslc-last-analysed-container').innerHTML = data.last_analysed;
            }
            const j = data.job;
            if (!j) return;

            const pct = (d, t) => t ? Math.round(100 * d / t) : 100;
            const parts = [
                ['Crawl',  j.crawl_done, j.crawl_total, false],
                ['OpenAI', j.ai_done,    j.ai_total,    j.ai_stopped],
                ['Moz',    j.moz_done,   j.moz_total,   j.moz_stopped],
            ];
            const totalWork = j.crawl_total + j.ai_total + j.moz_total;
            const doneWork  = j.crawl_done + j.ai_done + j.moz_done
                + (j.ai_stopped ? j.ai_total - j.ai_done : 0)
                + (j.moz_stopped ? j.moz_total - j.moz_done : 0);
            const overall = j.status === 'done' ? 100 : Math.min(99, pct(doneWork, totalWork));

            document.getElementById('nslc-progress-bar').style.width = overall + '%';
            document.getElementById('nslc-progress-bar').style.background =
                j.status === 'cancelled' ? '#999' : (j.status === 'done' ? '#28a745' : '#0073aa');
            document.getElementById('nslc-progress-summary').textContent =
                (j.status === 'running' ? 'Running' : j.status === 'done' ? 'Complete' : 'Cancelled')
                + ' · ' + overall + '% · ' + j.links + ' link(s) in ' + j.posts + ' post(s) · ' + nslc_fmt_time(j.elapsed);
            document.getElementById('nslc-progress-phases').innerHTML = parts.map(([name, d, t, stopped]) =>
                '<span style="margin-right:18px;"><strong>' + name + '</strong> ' + d + '/' + t
                + (stopped ? ' <em style="color:#b32d2e;">stopped</em>' : (d >= t && t ? ' ✓' : '')) + '</span>'
            ).join('') + (j.ai_total < j.crawl_done ? '<span style="color:#777;">(OpenAI total = pages crawled successfully)</span>' : '');

            const running = j.status === 'running';
            document.getElementById('nslc-job-cancel').style.display = running ? 'inline-block' : 'none';
            document.getElementById('nslc-analyze-btn').disabled = running;
        }

        async function nslc_job_loop() {
            if (nslcJob.running) return;
            nslcJob.running = true;
            nslcJob.cancelled = false;
            document.getElementById('nslc-job-resume').style.display = 'none';

            while (nslcJob.running && !nslcJob.cancelled) {
                let data;
                try {
                    const r = await nslc_post({ action: 'nslc_job_step', nonce: NSLC_JOB_NONCE, log_offset: nslcJob.logOffset });
                    if (!r.success) throw new Error((r.data && r.data.message) || 'Step failed');
                    data = r.data;
                    nslcJob.failures = 0;
                } catch (e) {
                    nslcJob.failures++;
                    nslc_append_log(['  ⚠ Step error: ' + e.message + (nslcJob.failures < 4 ? ' — retrying…' : '')]);
                    if (nslcJob.failures >= 4) {
                        nslc_append_log(['  ⏸ Paused after repeated errors. Click "Resume" to continue.']);
                        document.getElementById('nslc-job-resume').style.display = 'inline-block';
                        break;
                    }
                    await new Promise(r => setTimeout(r, 3000 * nslcJob.failures));
                    continue;
                }

                nslc_apply_payload(data);
                if (data.busy) {
                    await new Promise(r => setTimeout(r, 2000)); // another tab is stepping
                    continue;
                }
                if (!data.job || data.job.status !== 'running') break;
            }
            nslcJob.running = false;
            document.getElementById('nslc-analyze-btn').disabled = false;
        }

        function nslc_run_analysis(form) {
            const container = document.getElementById('nslc-progress-container');
            container.style.display = 'block';
            document.getElementById('nslc-progress-output').textContent = '';
            document.getElementById('nslc-progress-summary').textContent = 'Starting: extracting links…';
            document.getElementById('nslc-progress-bar').style.width = '2%';
            document.getElementById('nslc-analyze-btn').disabled = true;
            nslcJob.logOffset = 0;
            nslcJob.lastTable = '';
            container.scrollIntoView({ behavior: 'smooth', block: 'nearest' });

            const fd = new FormData(form);
            fd.append('action', 'nslc_job_start');
            nslc_post(fd)
                .then(r => {
                    if (!r.success) throw new Error((r.data && r.data.message) || 'Could not start the analysis.');
                    nslc_apply_payload(r.data);
                    nslc_job_loop();
                })
                .catch(e => {
                    nslc_append_log(['✗ ' + e.message]);
                    document.getElementById('nslc-progress-summary').textContent = 'Not started';
                    document.getElementById('nslc-analyze-btn').disabled = false;
                });
        }

        // Kept for compatibility: reload tables and job state.
        function nslc_refresh_results_table() {
            return nslc_post({ action: 'nslc_job_status', nonce: NSLC_JOB_NONCE, log_offset: 0 })
                .then(r => {
                    if (!r.success) return;
                    const d = r.data;
                    if (d.job) {
                        document.getElementById('nslc-progress-container').style.display = 'block';
                        document.getElementById('nslc-progress-output').textContent = '';
                    }
                    nslc_apply_payload(d);
                    if (d.job && d.job.status === 'running') {
                        nslc_append_log(['  ↻ Resuming analysis after page load…']);
                        nslc_job_loop();
                    }
                })
                .catch(e => console.error('[NSLC] Status error:', e.message));
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('nslc-job-cancel').addEventListener('click', function() {
                if (!confirm('Stop the analysis? Finished rows are kept.')) return;
                nslcJob.cancelled = true;
                nslc_post({ action: 'nslc_job_cancel', nonce: NSLC_JOB_NONCE })
                    .then(r => { if (r.success) nslc_apply_payload(r.data); });
            });
            document.getElementById('nslc-job-resume').addEventListener('click', function() {
                nslcJob.failures = 0;
                nslc_job_loop();
            });
            nslc_refresh_results_table(); // load tables; resume a running job
        });
        </script>

        <!-- Progress Container -->
        <div id="nslc-progress-container" style="display:none; margin-top:20px; padding:15px; background:#f9f9f9; border:1px solid #ddd; border-radius:5px;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px;">
                <h3 style="margin:0;">Analysis Progress</h3>
                <span>
                    <button type="button" id="nslc-job-resume" class="button" style="display:none;">Resume</button>
                    <button type="button" id="nslc-job-cancel" class="button" style="display:none;">Cancel</button>
                </span>
            </div>
            <div style="margin:12px 0 6px; height:10px; background:#e2e4e7; border-radius:5px; overflow:hidden;">
                <div id="nslc-progress-bar" style="height:100%; width:0; background:#0073aa; transition:width .4s ease;"></div>
            </div>
            <div id="nslc-progress-summary" style="font-size:13px; color:#333;"></div>
            <div id="nslc-progress-phases" style="font-size:12px; color:#555; margin:6px 0 10px;"></div>
            <details open>
                <summary style="cursor:pointer; color:#0073aa;">Log</summary>
                <pre id="nslc-progress-output" style="background:#fff; padding:10px; border-radius:3px; max-height:300px; overflow-y:auto; font-family:monospace; font-size:12px; margin-top:8px;"></pre>
            </details>
        </div>

        <!-- Last Analysed Container (populated via AJAX) -->
        <div id="nslc-last-analysed-container"></div>

        <!-- Results Container (populated via AJAX) -->
        <div id="nslc-results-container"></div>
    </div>
    
    <?php
}
