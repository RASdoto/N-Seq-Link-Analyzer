<?php

if (!defined('ABSPATH')) {
    exit;
}

function nslc_render_post_filters() {
    global $wpdb;

    // Get unique author IDs from posts table (handles backup databases with orphaned author IDs)
    $author_ids = $wpdb->get_col(
        "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' ORDER BY post_author"
    );

    $authors = [];
    if (!empty($author_ids)) {
        foreach ($author_ids as $author_id) {
            $user = get_user_by('id', $author_id);
            if ($user) {
                // User exists
                $authors[] = $user;
            } else {
                // User doesn't exist - create object with author ID as display name
                $obj = new stdClass();
                $obj->ID = $author_id;
                $obj->display_name = 'Author ID: ' . $author_id;
                $authors[] = $obj;
            }
        }
    }

    // Get all posts for JavaScript
    // Only the 4 fields the list needs (not full post objects with content,
    // meta and term caches), which keeps this fast on large sites.
    $all_posts = $wpdb->get_results(
        "SELECT ID, post_title, post_date, post_author FROM {$wpdb->posts}
         WHERE post_type = 'post' AND post_status = 'publish'
         ORDER BY post_date DESC"
    );

    $posts_data = [];
    foreach ($all_posts as $post) {
        $posts_data[] = [
            'id' => intval($post->ID),
            'title' => $post->post_title,
            'date' => $post->post_date,
            'author_id' => intval($post->post_author),
        ];
    }
    ?>

    <!-- Store all posts as JSON for JavaScript to access -->
    <script type="application/json" id="nslc-posts-json"><?php echo wp_json_encode($posts_data); ?></script>

    <!-- New unified filter interface (always visible) -->
    <div id="nslc-post-filters-wrapper" style="background: #f1f1f1; border: 1px solid #ddd; border-radius: 6px; padding: 20px;">
        
        <!-- Author Filter (Always Visible) -->
        <div id="nslc-author-filter-row" style="margin-bottom: 20px;">
            <label for="nslc_author_id" style="display: block; margin-bottom: 8px; font-weight: 600;">Filter by Author</label>
            <select name="nslc_author_id" id="nslc_author_id" style="min-width: 250px;">
                <option value="">All Authors</option>
                <?php foreach ($authors as $author): ?>
                    <option value="<?php echo esc_attr($author->ID); ?>">
                        <?php echo esc_html($author->display_name); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <!-- Date Range Filter (Always Visible, Dropdown) -->
        <div id="nslc-date-filter-row" style="margin-bottom: 20px;">
            <label style="display: block; margin-bottom: 8px; font-weight: 600;">Filter by Date Range</label>
            <button type="button" id="nslc-date-picker-toggle" style="padding: 8px 12px; background: #fff; border: 1px solid #ddd; border-radius: 4px; cursor: pointer; font-size: 14px;">
                Date Range ▼
            </button>
            <span id="nslc-date-range-display" style="margin-left: 10px; color: #666; font-size: 14px;">No filter applied</span>
            
            <!-- Calendar picker (hidden initially, shown when button clicked) -->
            <div id="nslc-date-picker-container" style="display: none; margin-top: 15px; background: white; border: 1px solid #ddd; border-radius: 4px; padding: 15px;">
                <div style="display: flex; gap: 20px; align-items: flex-start;">
                    <!-- Calendar From -->
                    <div style="flex: 1;">
                        <h4 style="margin: 0 0 10px 0; font-size: 13px; font-weight: 600;">From Date</h4>
                        <div id="nslc-calendar-start" class="nslc-calendar" style="background: #f1f1f1; border: 1px solid #ddd; border-radius: 4px; padding: 10px;"></div>
                    </div>
                    
                    <!-- Calendar To -->
                    <div style="flex: 1;">
                        <h4 style="margin: 0 0 10px 0; font-size: 13px; font-weight: 600;">To Date</h4>
                        <div id="nslc-calendar-end" class="nslc-calendar" style="background: #f1f1f1; border: 1px solid #ddd; border-radius: 4px; padding: 10px;"></div>
                    </div>
                    
                    <!-- Quick Presets -->
                    <div style="flex: 0.8;">
                        <h4 style="margin: 0 0 10px 0; font-size: 13px; font-weight: 600;">Quick Select</h4>
                        <div style="display: flex; flex-direction: column; gap: 6px;">
                            <button type="button" class="nslc-preset" data-preset="7" style="padding: 6px 10px; background: #f1f1f1; border: 1px solid #ddd; border-radius: 3px; cursor: pointer; font-size: 12px;">Last 7 days</button>
                            <button type="button" class="nslc-preset" data-preset="30" style="padding: 6px 10px; background: #f1f1f1; border: 1px solid #ddd; border-radius: 3px; cursor: pointer; font-size: 12px;">Last 30 days</button>
                            <button type="button" class="nslc-preset" data-preset="90" style="padding: 6px 10px; background: #f1f1f1; border: 1px solid #ddd; border-radius: 3px; cursor: pointer; font-size: 12px;">Last 90 days</button>
                            <button type="button" class="nslc-preset" data-preset="last-year" style="padding: 6px 10px; background: #f1f1f1; border: 1px solid #ddd; border-radius: 3px; cursor: pointer; font-size: 12px;">Last year</button>
                            <button type="button" id="nslc-clear-dates" style="padding: 6px 10px; background: #f8f8f8; border: 1px solid #ddd; border-radius: 3px; cursor: pointer; font-size: 12px; color: #666;">Clear</button>
                        </div>
                    </div>
                </div>
                
                <!-- Hidden inputs for form submission -->
                <input type="hidden" name="nslc_date_from" id="nslc-date-from" value="">
                <input type="hidden" name="nslc_date_to" id="nslc-date-to" value="">
                
                <!-- Action buttons -->
                <div style="margin-top: 15px; padding-top: 15px; border-top: 1px solid #ddd;">
                    <button type="button" id="nslc-date-apply" style="padding: 6px 12px; background: #0073aa; color: white; border: none; border-radius: 3px; cursor: pointer; margin-right: 6px;">Apply</button>
                    <button type="button" id="nslc-date-clear-all" style="padding: 6px 12px; background: #f1f1f1; border: 1px solid #ddd; border-radius: 3px; cursor: pointer;">Close</button>
                </div>
            </div>
        </div>

        <!-- Filter Status Display -->
        <div id="nslc-filter-status" style="margin-bottom: 15px; padding: 12px; background: #f9f9f9; border: 1px solid #ddd; border-radius: 4px; border-left: 4px solid #0073aa;">
            <div style="margin-bottom: 8px;">
                <strong style="color: #333; font-size: 14px;">Filtered Results:</strong>
                <span id="nslc-filter-count-display" style="color: #0073aa; font-weight: bold; font-size: 14px;">0 posts</span>
            </div>
            <span id="nslc-filter-status-text" style="color: #666; font-size: 12px;">No filters applied - showing all posts</span>
        </div>
        
        <!-- Select All & Manual Post List -->
        <div id="nslc-post-list-row">
            <label style="margin-bottom: 10px; display: block;">
                <input type="checkbox" id="nslc-select-all-filtered">
                <strong>Select All Posts in List</strong>
            </label>
            <div style="margin-bottom: 15px; padding: 10px; background: #f0f8ff; border: 1px solid #b3d9ff; border-radius: 4px;">
                <strong style="color: #333;">Selected:</strong>
                <span id="nslc-selected-count-display" style="color: #0073aa; font-weight: bold;">0 posts</span>
            </div>
            
            <!-- Post List Container (will be populated dynamically) -->
            <div id="nslc-manual-posts-container" style="max-height:400px; overflow-y: auto; border:1px solid #ddd; padding:10px; background: white; border-radius: 4px;">
                <!-- Posts will be rendered here by JavaScript -->
            </div>
        </div>
        
    </div> <!-- End of nslc-post-filters-wrapper -->

    <!-- CSS for Calendar Widget -->
    <style>
        /* ========== Calendar Styling ========== */
        .nslc-calendar {
            min-width: 250px;
            flex: 0 0 auto;
        }
        
        .nslc-calendar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
            padding-bottom: 8px;
            border-bottom: 1px solid #eee;
        }
        
        .nslc-calendar-header button {
            background: none;
            border: none;
            cursor: pointer;
            font-size: 16px;
            padding: 0;
            width: 24px;
            height: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #0073aa;
        }
        
        .nslc-calendar-header button:hover {
            background: #f0f0f0;
            border-radius: 3px;
        }
        
        .nslc-calendar-month {
            font-weight: bold;
            text-align: center;
            font-size: 13px;
            flex: 1;
        }
        
        .nslc-weekdays {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 2px;
            margin-bottom: 6px;
        }
        
        .nslc-weekday {
            text-align: center;
            font-size: 11px;
            font-weight: bold;
            color: #666;
            padding: 4px 0;
        }
        
        .nslc-days {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 2px;
        }
        
        .nslc-day {
            aspect-ratio: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            cursor: pointer;
            border-radius: 3px;
            border: 1px solid transparent;
            background: white;
            color: #333;
            transition: all 0.2s ease;
        }
        
        .nslc-day:hover:not(.other-month) {
            background: #e8f1ff;
            border-color: #0073aa;
        }
        
        .nslc-day.other-month {
            color: #ccc;
            cursor: default;
        }
        
        .nslc-day.selected {
            background: #0073aa;
            color: white;
            font-weight: bold;
        }
        
        .nslc-day.in-range {
            background: #cce5ff;
            color: #000;
        }
        
        /* ========== Responsive Design Below 900px ========== */
        @media (max-width: 900px) {
            #nslc-date-picker-container > div {
                flex-direction: column;
                gap: 15px;
            }
            
            #nslc-date-picker-container > div > div {
                flex: 1 1 100%;
                width: 100%;
            }
            
            .nslc-calendar {
                width: 100%;
                min-width: auto;
            }
        }
        
        /* ========== Responsive Design Below 768px (Mobile) ========== */
        @media (max-width: 768px) {
            .nslc-calendar {
                width: 100%;
                min-width: auto;
                font-size: 11px;
            }
        }
    </style>

    <!-- JavaScript: Calendar Widget Class + Event Handlers -->
    <script>
        class NslcDateRangePicker {
            constructor() {
                this.startDate = null;
                this.endDate = null;
                const nextMonth = new Date();
                nextMonth.setMonth(nextMonth.getMonth() + 1);
                this.displayMonth = { start: new Date(), end: nextMonth };
                this.listenersAttached = false;
                this.init();
            }

            init() {
                this.renderCalendars();
                this.attachEventListeners();
            }

            renderCalendars() {
                this.renderCalendar('start');
                this.renderCalendar('end');
            }

            renderCalendar(type) {
                const containerId = `nslc-calendar-${type}`;
                const container = document.getElementById(containerId);
                const displayDate = this.displayMonth[type];

                let html = '<div class="nslc-calendar-header">';
                html += '<button type="button" data-action="prev" data-type="' + type + '">←</button>';
                html += '<div class="nslc-calendar-month">' + this.formatMonth(displayDate) + '</div>';
                html += '<button type="button" data-action="next" data-type="' + type + '">→</button>';
                html += '</div>';

                html += '<div class="nslc-weekdays">';
                ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].forEach(day => {
                    html += '<div class="nslc-weekday">' + day + '</div>';
                });
                html += '</div>';

                html += '<div class="nslc-days">';
                const days = this.getDaysInMonth(displayDate);
                days.forEach(day => {
                    const classes = ['nslc-day'];
                    if (day === null) {
                        classes.push('other-month');
                        html += '<div class="' + classes.join(' ') + '"></div>';
                    } else {
                        const dateStr = this.formatDateStr(new Date(displayDate.getFullYear(), displayDate.getMonth(), day));
                        if (this.startDate && this.formatDateStr(this.startDate) === dateStr) {
                            classes.push('selected');
                        }
                        if (this.endDate && this.formatDateStr(this.endDate) === dateStr) {
                            classes.push('selected');
                        }
                        if (this.startDate && this.endDate && new Date(dateStr) > this.startDate && new Date(dateStr) < this.endDate) {
                            classes.push('in-range');
                        }
                        html += '<div class="' + classes.join(' ') + '" data-date="' + dateStr + '">' + day + '</div>';
                    }
                });
                html += '</div>';

                container.innerHTML = html;
            }

            getDaysInMonth(date) {
                const firstDay = new Date(date.getFullYear(), date.getMonth(), 1);
                const lastDay = new Date(date.getFullYear(), date.getMonth() + 1, 0);
                const days = [];

                for (let i = 0; i < firstDay.getDay(); i++) {
                    days.push(null);
                }

                for (let i = 1; i <= lastDay.getDate(); i++) {
                    days.push(i);
                }

                return days;
            }

            formatMonth(date) {
                return new Intl.DateTimeFormat('en-US', { month: 'long', year: 'numeric' }).format(date);
            }

            formatDateStr(date) {
                return date.toISOString().split('T')[0];
            }

            attachEventListeners() {
                if (this.listenersAttached) {
                    return;
                }
                this.listenersAttached = true;

                const picker = this;
                const container = document.getElementById('nslc-date-picker-container');
                
                // Toggle button listener
                const toggleBtn = document.getElementById('nslc-date-picker-toggle');
                if (toggleBtn) {
                    toggleBtn.addEventListener('click', function(e) {
                        e.preventDefault();
                        container.style.display = container.style.display === 'none' ? 'block' : 'none';
                    });
                }
                
                // Delegated listener for calendar interactions
                document.addEventListener('click', function(e) {
                    if (e.target.classList.contains('nslc-day') && !e.target.classList.contains('other-month')) {
                        const dateStr = e.target.getAttribute('data-date');
                        picker.selectDate(dateStr);
                    } else if (e.target.hasAttribute('data-action') && e.target.hasAttribute('data-type')) {
                        const action = e.target.getAttribute('data-action');
                        const type = e.target.getAttribute('data-type');
                        if (action === 'prev') {
                            picker.displayMonth[type].setMonth(picker.displayMonth[type].getMonth() - 1);
                        } else {
                            picker.displayMonth[type].setMonth(picker.displayMonth[type].getMonth() + 1);
                        }
                        picker.renderCalendars();
                    }
                });

                // Preset buttons
                document.querySelectorAll('.nslc-preset').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        const preset = btn.getAttribute('data-preset');
                        const today = new Date();
                        let startDate, endDate;

                        if (preset === 'last-year') {
                            const lastYear = today.getFullYear() - 1;
                            startDate = new Date(lastYear, 0, 1);
                            endDate = new Date(lastYear, 11, 31);
                        } else {
                            const days = parseInt(preset);
                            startDate = new Date(today);
                            startDate.setDate(startDate.getDate() - days);
                            endDate = new Date(today);
                        }

                        picker.startDate = startDate;
                        picker.endDate = endDate;
                        picker.displayMonth.start = new Date(startDate);
                        picker.displayMonth.end = new Date(endDate);
                        picker.updateDateDisplay();
                        picker.renderCalendars();
                        applyFilters();
                    });
                });

                // Clear dates button
                const clearBtn = document.getElementById('nslc-clear-dates');
                if (clearBtn) {
                    clearBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        picker.startDate = null;
                        picker.endDate = null;
                        picker.updateDateDisplay();
                        picker.renderCalendars();
                        applyFilters();
                    });
                }

                // Apply and close buttons
                const applyBtn = document.getElementById('nslc-date-apply');
                if (applyBtn) {
                    applyBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        applyFilters();
                    });
                }

                const closeAllBtn = document.getElementById('nslc-date-clear-all');
                if (closeAllBtn) {
                    closeAllBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        container.style.display = 'none';
                    });
                }
            }

            selectDate(dateStr) {
                const selectedDate = new Date(dateStr);
                if (!this.startDate) {
                    this.startDate = selectedDate;
                } else if (!this.endDate && selectedDate >= this.startDate) {
                    this.endDate = selectedDate;
                } else {
                    this.startDate = selectedDate;
                    this.endDate = null;
                }
                this.updateDateDisplay();
                this.renderCalendars();
            }

            updateDateDisplay() {
                const fromInput = document.getElementById('nslc-date-from');
                const toInput = document.getElementById('nslc-date-to');

                if (this.startDate && fromInput) {
                    fromInput.value = this.formatDateStr(this.startDate);
                } else if (fromInput) {
                    fromInput.value = '';
                }

                if (this.endDate && toInput) {
                    toInput.value = this.formatDateStr(this.endDate);
                } else if (toInput) {
                    toInput.value = '';
                }

                this.updateFilterDisplay();
            }

            updateFilterDisplay() {
                const displayElem = document.getElementById('nslc-date-range-display');
                if (!displayElem) return;

                if (this.startDate && this.endDate) {
                    const from = this.formatDateStr(this.startDate);
                    const to = this.formatDateStr(this.endDate);
                    displayElem.textContent = `${from} to ${to}`;
                } else if (this.startDate) {
                    const from = this.formatDateStr(this.startDate);
                    displayElem.textContent = `From ${from}`;
                } else {
                    displayElem.textContent = 'No filter applied';
                }
            }
        }

        // Global state management
        const filterState = {
            allPosts: [],
            filteredPosts: [],
            selectedPostIds: [],
            filters: {
                author: null,
                dateFrom: null,
                dateTo: null
            }
        };

        // Initialize
        document.addEventListener('DOMContentLoaded', function() {
            // Load posts from embedded JSON
            const postsJsonElem = document.getElementById('nslc-posts-json');
            if (postsJsonElem) {
                filterState.allPosts = JSON.parse(postsJsonElem.textContent);
            }

            // Initialize calendar picker
            window.dateRangePicker = new NslcDateRangePicker();

            // Load initial post list
            applyFilters();

            // Wire event listeners
            const authorSelect = document.getElementById('nslc_author_id');
            if (authorSelect) {
                authorSelect.addEventListener('change', function() {
                    filterState.filters.author = this.value || null;
                    applyFilters();
                });
            }

            const selectAllBtn = document.getElementById('nslc-select-all-filtered');
            if (selectAllBtn) {
                selectAllBtn.addEventListener('change', function() {
                    const container = document.getElementById('nslc-manual-posts-container');
                    const checkboxes = container.querySelectorAll('.nslc-post-checkbox');
                    checkboxes.forEach(cb => cb.checked = this.checked);
                    
                    // Update filterState.selectedPostIds
                    if (this.checked) {
                        filterState.selectedPostIds = Array.from(checkboxes).map(cb => parseInt(cb.value));
                    } else {
                        filterState.selectedPostIds = [];
                    }
                    
                    updateCounter();
                });
            }
        });

        // Apply filters to posts
        function applyFilters() {
            let posts = [...filterState.allPosts];

            // Get author filter from dropdown
            const authorSelect = document.getElementById('nslc_author_id');
            const author = authorSelect ? authorSelect.value : null;

            // Get date filters from hidden inputs
            const dateFromInput = document.getElementById('nslc-date-from');
            const dateToInput = document.getElementById('nslc-date-to');
            const dateFrom = dateFromInput ? dateFromInput.value : null;
            const dateTo = dateToInput ? dateToInput.value : null;

            // Apply author filter
            if (author) {
                posts = posts.filter(p => p.author_id == author);
            }

            // Apply date filter
            if (dateFrom || dateTo) {
                posts = posts.filter(post => {
                    const postDate = new Date(post.date);
                    if (dateFrom) {
                        const fromDate = new Date(dateFrom);
                        if (postDate < fromDate) return false;
                    }
                    if (dateTo) {
                        const toDate = new Date(dateTo);
                        toDate.setDate(toDate.getDate() + 1); // Make inclusive
                        if (postDate >= toDate) return false;
                    }
                    return true;
                });
            }

            filterState.filteredPosts = posts;
            filterState.selectedPostIds = []; // Reset selections

            // Reset select all button
            const selectAllBtn = document.getElementById('nslc-select-all-filtered');
            if (selectAllBtn) {
                selectAllBtn.checked = false;
                selectAllBtn.indeterminate = false;
            }

            renderFilteredPostList();
            updateCounter();
            updateFilterStatus();
        }

        function nslcEscapeHtml(str) {
            const d = document.createElement('div');
            d.textContent = String(str == null ? '' : str);
            return d.innerHTML;
        }

        // Render post list
        function renderFilteredPostList() {
            const container = document.getElementById('nslc-manual-posts-container');
            const selectAllBtn = document.getElementById('nslc-select-all-filtered');

            if (filterState.filteredPosts.length === 0) {
                container.innerHTML = '<p style="text-align: center; color: #999;">No posts match current filters</p>';
                if (selectAllBtn) selectAllBtn.disabled = true;
                return;
            }

            if (selectAllBtn) selectAllBtn.disabled = false;

            let html = '';
            filterState.filteredPosts.forEach(post => {
                const postDate = new Date(post.date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
                html += '<label style="display:block; margin-bottom:8px; cursor: pointer;">';
                html += '<input type="checkbox" name="nslc_manual_posts[]" value="' + post.id + '" class="nslc-post-checkbox" /> ';
                html += '<strong>' + nslcEscapeHtml(post.title) + '</strong>';
                html += ' <span style="color: #999; font-size: 12px;">(' + postDate + ')</span>';
                html += '</label>';
            });

            container.innerHTML = html;
            attachCheckboxListeners();
        }

        // Attach checkbox listeners
        function attachCheckboxListeners() {
            const container = document.getElementById('nslc-manual-posts-container');
            const checkboxes = container.querySelectorAll('.nslc-post-checkbox');
            
            // Remove old listeners by cloning and replacing
            const selectAllBtn = document.getElementById('nslc-select-all-filtered');
            
            checkboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    const allCheckboxes = container.querySelectorAll('.nslc-post-checkbox');
                    filterState.selectedPostIds = Array.from(allCheckboxes)
                        .filter(cb => cb.checked)
                        .map(cb => parseInt(cb.value));
                    
                    // Update select all button state
                    if (selectAllBtn) {
                        const allChecked = Array.from(allCheckboxes).every(cb => cb.checked);
                        const someChecked = Array.from(allCheckboxes).some(cb => cb.checked);
                        selectAllBtn.checked = allChecked;
                        selectAllBtn.indeterminate = someChecked && !allChecked;
                    }
                    
                    updateCounter();
                });
            });
        }

        // Update counters
        function updateCounter() {
            const count = filterState.selectedPostIds.length;
            const countDisplay = document.getElementById('nslc-selected-count-display');
            if (countDisplay) {
                countDisplay.textContent = count === 1 ? '1 post' : `${count} posts`;
            }
            const buttonCount = document.getElementById('nslc-selected-urls-count');
            if (buttonCount) {
                buttonCount.textContent = count;
            }
        }

        // Update filter status display
        function updateFilterStatus() {
            // Update filtered count
            const filteredCountDisplay = document.getElementById('nslc-filter-count-display');
            if (filteredCountDisplay) {
                const postCount = filterState.filteredPosts.length;
                filteredCountDisplay.textContent = postCount === 1 ? '1 post' : `${postCount} posts`;
            }

            const statusText = document.getElementById('nslc-filter-status-text');
            if (!statusText) return;

            const authorSelect = document.getElementById('nslc_author_id');
            const dateFromInput = document.getElementById('nslc-date-from');
            const dateToInput = document.getElementById('nslc-date-to');

            const author = authorSelect ? authorSelect.value : null;
            const dateFrom = dateFromInput ? dateFromInput.value : null;
            const dateTo = dateToInput ? dateToInput.value : null;

            let status = '';

            if (!author && !dateFrom && !dateTo) {
                status = 'No filters applied - showing all posts';
            } else {
                const parts = [];
                if (author) {
                    const authorName = authorSelect.options[authorSelect.selectedIndex].text;
                    parts.push(`Author: ${authorName}`);
                }
                if (dateFrom || dateTo) {
                    const from = dateFrom || '∞';
                    const to = dateTo || '∞';
                    parts.push(`Dates: ${from} to ${to}`);
                }
                status = parts.join(' | ');
            }

            statusText.textContent = status;
        }
    </script>

    <?php
}

function nslc_is_valid_url( $url ) {
    return filter_var( $url, FILTER_VALIDATE_URL ) !== false;
}

