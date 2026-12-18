jQuery(document).ready(function($) {
    
    // =======================================================
    // 1. HELPER: Selection Counter
    // =======================================================
    function updateSelectionCount() {
        var count = $('.option-select:checked').length;
        if (count > 0) {
            $('#selection-count').text(count + ' item' + (count === 1 ? '' : 's') + ' selected');
        } else {
            $('#selection-count').text(''); 
        }
    }
    
    // =======================================================
    // HELPER: Live Update Tab Counts
    // =======================================================
    function updateTabCounts( itemsMovedToTrash ) {
        var $activeCount = $('.subsubsub .all .count');
        var currentActive = parseInt( $activeCount.text().replace(/\D/g,'') ); 
        if (!isNaN(currentActive)) {
            $activeCount.text('(' + (currentActive - itemsMovedToTrash) + ')');
        }

        var $trashCount = $('.subsubsub .trash .count');
        var currentTrash = parseInt( $trashCount.text().replace(/\D/g,'') );
        if (!isNaN(currentTrash)) {
            $trashCount.text('(' + (currentTrash + itemsMovedToTrash) + ')');
        }
    }

    // =======================================================
    // 2. SELECTION TOOLS 
    // =======================================================

    $('#btn-invert-selection').on('click', function() {
        $('.option-select').each(function() {
            $(this).prop('checked', !$(this).prop('checked'));
        });
        $('#is-global-select').val(0); 
        $('#global-select-notice').hide();
        updateSelectionCount(); 
    });

    $('#btn-select-global').on('click', function() {
        $('.option-select').prop('checked', true);
        $('#select-all').prop('checked', true);
        $('input[name="is_global_select"]').val(1);
        $('#global-select-notice').slideDown();
        updateSelectionCount(); 
    });

    $(document).on('change', '.option-select, #select-all', function() {
        if ($(this).attr('id') === 'select-all') {
             $('.option-select').prop('checked', $(this).prop('checked'));
        }
        if (!$(this).prop('checked')) {
            $('input[name="is_global_select"]').val(0);
            $('#global-select-notice').slideUp();
        }
        updateSelectionCount(); 
    });

    // =======================================================
    // 3. EXPORT HANDLER
    // =======================================================
    $('form#export-selected-form button, form#export-selected-json-form button').on('click', function(e){
        var $form = $(this).closest('form');
        var isGlobal = $form.find('input[name="is_global_select"]').val() == '1';
        
        if (isGlobal) return true; 

        var selected = []; 
        $('.option-select:checked').each(function(){ selected.push($(this).val()); });
        
        if(selected.length === 0) { 
            alert('Please select options to export.'); 
            e.preventDefault(); 
            return; 
        }
        $form.find('input[name^="selected_options"]').val(selected.join(','));
    });

    // =======================================================
    // 4. HELPER: Context-Aware Warnings
    // =======================================================
    function getSmartWarning(action, status) {
        status = status.trim();
        if (action === 'delete') {
            if (status.includes('Active') || status.includes('Core')) return "⛔️ DANGER: This option belongs to an ACTIVE plugin or Core.\n\nDeleting it WILL likely break your site.\n\nAre you sure?";
            if (status.includes('Orphaned')) return "✅ This looks like an ORPHANED option.\nSafe to delete, but ensure you have a backup.";
            return "⚠️ Warning: Owner UNKNOWN.\nProceed only if you know what this option does.";
        }
        if (action === 'toggle') {
            if (status.includes('Active')) return "⚠️ Caution: Changing Autoload for an ACTIVE plugin may hurt performance.\n\nContinue?";
            return "⚠️ Toggle Autoload for this option?";
        }
        return "Are you sure?";
    }

    // =======================================================
    // 5. ACTION HANDLERS
    // =======================================================
    
    // Toggle Autoload (Use .off to prevent duplicates)
    $(document).off('click', '.btn-toggle-autoload').on('click', '.btn-toggle-autoload', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var $row = $btn.closest('tr');
        var currentStatus = $row.find('.column-status').text();
        if (!confirm(getSmartWarning('toggle', currentStatus))) return;

        $btn.prop('disabled', true);
        var optionName = $row.data('option-name');

        $.post(sacaData.ajax_url, {
            action: 'saca_manage_option',
            sub_action: 'toggle',
            option_name: optionName,
            nonce: sacaData.nonce
        }, function(response) {
            $btn.prop('disabled', false);
            if (response.success) {
                var newDisplay = response.data.new_display;
                var $badge = $row.find('.column-autoload span');
                $badge.text(newDisplay);
                if (newDisplay === 'Enabled') {
                    $badge.removeClass('autoload-off').addClass('autoload-on');
                } else {
                    $badge.removeClass('autoload-on').addClass('autoload-off');
                }
            } else {
                alert('Error: ' + response.data.message);
            }
        });
    });

    // Delete Option (Use .off to prevent duplicates)
    $(document).off('click', '.btn-delete-option').on('click', '.btn-delete-option', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var $row = $btn.closest('tr');
        var currentStatus = $row.find('.column-status').text();
        if (!confirm(getSmartWarning('delete', currentStatus))) return;
        
        var optionName = $row.data('option-name');
        
        $.post(sacaData.ajax_url, {
            action: 'saca_delete_option',
            sub_action: 'delete',
            option_name: optionName,
            _wpnonce: sacaData.delete_nonce 
        }, function(response) {
            if (response.success) {
                $row.css('background-color', '#ffcccc').fadeOut(500, function(){ $(this).remove(); });
                updateTabCounts(1); 
                setTimeout(updateSelectionCount, 600); 
            } else {
                alert('Error: ' + response.data.message);
            }
        });
    });
    
    // =======================================================
    // 6. BULK ACTIONS HANDLER
    // =======================================================
    $('#btn-apply-bulk').off('click').on('click', function() {
        var action = $('#bulk-action-selector').val();
        if (action === '-1') { alert('Please select a Bulk Action.'); return; }

        var selected = [];
        var stats = { total: 0, active: 0, core: 0, enabled: 0, disabled: 0 };

        $('.option-select:checked').each(function() { 
            var $row = $(this).closest('tr');
            var status = $row.find('.column-status').text().trim(); 
            var autoload = $row.find('.column-autoload').text().trim(); 

            selected.push($(this).val());
            stats.total++;

            if (status.includes('Active') || status.includes('Theme')) stats.active++;
            if (status.includes('Core') || status.includes('Critical')) stats.core++;
            if (autoload.includes('Enabled')) stats.enabled++; else stats.disabled++;
        });

        if (stats.total === 0) { alert('No options selected.'); return; }

        var confirmMsg = "";
        if (action === 'delete') {
            confirmMsg = "🗑️ BULK DELETE SUMMARY:\n--------------------------------\nTotal Items: " + stats.total + "\n";
            if (stats.core > 0)   confirmMsg += "🚨 CRITICAL: Includes " + stats.core + " CORE options!\n";
            if (stats.active > 0) confirmMsg += "⚠️ WARNING: Includes " + stats.active + " ACTIVE items.\n";
            confirmMsg += "\nIf you proceed, these will be PERMANENTLY deleted.\nAre you sure?";
            
            if (!confirm(confirmMsg)) return;
            if (stats.active > 0 || stats.core > 0) {
                if (!confirm("🛑 STOP & READ:\nYou are deleting ACTIVE components.\nDo you have a Database Backup?")) return;
            }
        } 
        else if (action === 'toggle') {
            confirmMsg = "🔄 BULK TOGGLE SUMMARY:\n--------------------------------\nTotal Items: " + stats.total + "\n";
            confirmMsg += "• Turning OFF: " + stats.enabled + "\n• Turning ON:  " + stats.disabled + "\n\nProceed?";
            if (!confirm(confirmMsg)) return;
        }

        var $btn = $(this);
        $btn.prop('disabled', true).text('Processing...');

        $.post(sacaData.ajax_url, {
            action: 'saca_bulk_action',
            nonce: sacaData.nonce,
            bulk_type: action,
            options: selected
        }, function(response) {
            $btn.prop('disabled', false).text('Apply');
            if (response.success) {
                alert('Success! Processed ' + response.data.processed + ' options.');
                location.reload(); 
            } else {
                alert('Error: ' + (response.data.message || 'Unknown error'));
            }
        });
    });

    // =======================================================
    // 7. EXTERNAL SEARCH (The Detective)
    // =======================================================
    
    function guessSearchTerm(optionName) {
        var parts = optionName.split('_');
        if (parts.length >= 2) {
            if(parts[0].length < 4 && parts.length > 1) return parts[0] + ' ' + parts[1];
            return parts[0];
        }
        return optionName;
    }

    $(document).off('click', '.btn-external-search').on('click', '.btn-external-search', function(e) {
        e.preventDefault();
        var $row = $(this).closest('tr');
        var optionName = $row.data('option-name');
        
        // 1. Guess & Prompt
        var defaultTerm = guessSearchTerm(optionName);
        var guessPrefix = defaultTerm + '_'; // For the form input
        var searchTerm = prompt("Search WordPress.org for likely owner?\n\nEdit search keyword:", defaultTerm);
        
        if (!searchTerm || searchTerm.trim() === '') return;

        // 2. Build Modal Structure (SPLIT VIEW)
        var layoutHtml = `
            <div style="margin-bottom:20px; padding-bottom:20px; border-bottom:1px solid #eee;">
                <h4 style="margin:0 0 10px;">WordPress.org Matches</h4>
                <div id="am-internal-results" style="background:#f6f7f7; border:1px solid #ddd; padding:10px; max-height:200px; overflow-y:auto;">
                    <span class="spinner is-active" style="float:none; margin:0;"></span> Searching Directory...
                </div>
            </div>
            <div>
                <h4 style="margin:0 0 10px;">Add to Database</h4>
                <div style="display:flex; gap:10px; align-items:flex-end;">
                    <div style="flex:1;">
                        <label style="font-size:11px; font-weight:bold; display:block;">Signature (Prefix):</label>
                        <input type="text" id="am-new-prefix" value="${guessPrefix}" style="width:100%;" placeholder="e.g. wpseo_">
                    </div>
                    <div style="flex:2;">
                        <label style="font-size:11px; font-weight:bold; display:block;">Owner Name:</label>
                        <input type="text" id="am-new-owner" placeholder="Name..." style="width:100%;">
                    </div>
                    <button type="button" id="am-btn-save-signature" class="button button-primary">Save</button>
                </div>
                <p style="font-size:10px; color:#666; margin-top:5px;">Tip: Click a result above to auto-fill the Owner Name.</p>
            </div>
        `;

        $('#am-search-modal').css('display', 'flex');
        $('#am-modal-title').text('Searching for: ' + searchTerm);
        $('#am-modal-results').html(layoutHtml);

        // 3. Perform Search
        $.post(sacaData.ajax_url, {
            action: 'saca_wporg_search',
            nonce: sacaData.nonce,
            term: searchTerm
        }, function(response) {
            var resHtml = '';
            if (response.success && response.data.results && response.data.results.length > 0) {
                resHtml += '<ul style="margin:0; list-style:none;">';
                $.each(response.data.results, function(i, item){
                    var icon = item.icon || ''; 
                    if(!icon) icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHBhdGggZmlsbD0iI2NjYyIgZD0iTTEwIDBhMTAgMTAgMCAxIDAgMTAgMTBtLTEgMTAuOGgtOC40TDYgNi40bDIuMS0yLjNMMTAgNi44bDIuMS0yLjNMMTQqNEwxOSA5LjJ2MS42eiIvPjwvc3ZnPg==';

                    resHtml += `
                        <li class="am-search-item" data-name="${item.name}" style="display:flex; gap:10px; padding:8px; background:#fff; border-bottom:1px solid #eee; cursor:pointer;">
                            <img src="${icon}" style="width:30px; height:30px; border-radius:3px; background:#eee;">
                            <div>
                                <strong style="color:#2271b1;">${item.name}</strong> 
                                <span style="font-size:10px; background:#eee; padding:2px 4px; border-radius:3px;">${item.type}</span>
                                <div style="font-size:11px; color:#666; margin-top:2px;">${item.desc}</div>
                            </div>
                        </li>`;
                });
                resHtml += '</ul>';
            } else {
                var googleUrl = 'https://www.google.com/search?q=wordpress+option+"' + encodeURIComponent(optionName) + '"';
                resHtml += '<p>No direct matches found. <a href="'+googleUrl+'" target="_blank" class="button button-small">Try Google Search</a></p>';
            }
            $('#am-internal-results').html(resHtml);
        });
    });

    $(document).on('click', '.am-search-item', function(){ 
        var name = $(this).data('name'); 
        $('#am-new-owner').val(name); 
        $('.am-search-item').css('background', '#fff'); 
        $(this).css('background', '#e5f5fa'); 
    });

    // Save Signature Logic - USE .off() to prevent duplicates
    $(document).off('click', '#am-btn-save-signature').on('click', '#am-btn-save-signature', function(e){ 
        e.preventDefault(); 
        var $btn = $(this); 
        var prefix = $('#am-new-prefix').val(); 
        var owner = $('#am-new-owner').val(); 
        
        if(!prefix || !owner) { alert('Please fill in both fields.'); return; } 
        
        $btn.prop('disabled', true).text('Saving...'); 
        
        $.post(sacaData.ajax_url, { 
            action: 'saca_ajax_add_signature', 
            prefix: prefix, 
            owner: owner, 
            _wpnonce: sacaData.scan_nonce 
        }, function(res){ 
            if(res.success) { 
                alert('Saved! Re-analyzing...'); 
                $('#am-search-modal').hide(); 
                
                // UX FIX: Automatically start analysis without asking "Are you sure?"
                performAnalysis(true); // Pass true to skip confirmation
            } else { 
                alert('Error: ' + res.data); 
                $btn.prop('disabled', false).text('Save'); 
            } 
        }); 
    });

    // Close Modal
    $(window).on('click', function(e) {
        if ($(e.target).is('.am-modal-overlay') || $(e.target).hasClass('am-modal-close')) {
            $('#am-search-modal').hide();
        }
    });
    
    // --- RESTORE ---
    $(document).off('click', '.btn-restore-option').on('click', '.btn-restore-option', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var trashId = $btn.data('trash-id');

        $btn.prop('disabled', true);
        
        $.post(sacaData.ajax_url, {
            action: 'saca_manage_option',
            sub_action: 'restore',
            trash_id: trashId,
            nonce: sacaData.nonce
        }, function(response) {
            if (response.success) {
                $btn.closest('tr').css('background-color', '#e7f7ed').fadeOut(500, function(){ $(this).remove(); });
                updateTabCounts(-1); 
            } else {
                alert('Error: ' + response.data.message);
                $btn.prop('disabled', false);
            }
        });
    });

    // --- PERMANENT DELETE ---
    $(document).off('click', '.btn-delete-permanent').on('click', '.btn-delete-permanent', function(e) {
        e.preventDefault();
        if(!confirm("This will permanently delete this data. There is no undo.\n\nAre you sure?")) return;

        var $btn = $(this);
        var trashId = $btn.data('trash-id');
        
        $.post(sacaData.ajax_url, {
            action: 'saca_manage_option',
            sub_action: 'delete_permanent',
            trash_id: trashId,
            nonce: sacaData.nonce
        }, function(response) {
            if (response.success) {
                $btn.closest('tr').css('background-color', '#ffcccc').fadeOut(500, function(){ $(this).remove(); });
            } else {
                alert('Error: ' + response.data.message);
            }
        });
    });
    
    // =======================================================
    // 8. ANALYSIS ENGINE (Unified Logic)
    // =======================================================
    
    // Core function to run the scan
    function performAnalysis(skipConfirm) {
        if (!skipConfirm) {
            if(!confirm('Start deep analysis? This may take a moment.')) return;
        }

        var $btn = $('#btn-run-analysis');
        $btn.prop('disabled', true).addClass('disabled');
        $('#analysis-progress-wrapper').slideDown();
        $('#analysis-status-text').text('Starting engine...');
        $('#analysis-progress-bar').css('width', '10%'); 

        $.post(sacaData.ajax_url, {
            action: 'saca_run_analysis_scan',
            _wpnonce: sacaData.scan_nonce
        }, function(response) {
            if (response.success) {
                $('#analysis-progress-bar').css('width', '100%').css('background-color', '#00a32a'); 
                $('#analysis-status-text').text('Analysis Complete! Reloading...');
                setTimeout(function() { location.reload(); }, 1000);
            } else {
                alert('Analysis Error: ' + (response.data || 'Unknown error'));
                $btn.prop('disabled', false).removeClass('disabled');
                $('#analysis-status-text').text('Failed.');
            }
        }).fail(function() {
            alert('Server Error. Analysis timed out.');
            $btn.prop('disabled', false).removeClass('disabled');
        });
    }

    // Button Click Handler
    $('#btn-run-analysis').off('click').on('click', function(e) {
        e.preventDefault();
        performAnalysis(false); // False = Show Confirmation
    });
    
});