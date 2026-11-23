// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * CAT Quiz attempt page.
 *
 * The server owns the clock and the served item: every item load returns the
 * seconds left, and the countdown restarts from that figure so a wrong client
 * clock cannot add time. No score, level or correctness ever reaches this page.
 *
 * @module     mod_mhcat/attempt
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
define(['jquery', 'core/ajax', 'core/notification', 'core/str'], function($, Ajax, Notification, Str) {

    var cmid = 0;
    var attemptid = 0;
    var total = 0;
    var timed = false;
    var deadline = 0;
    var timerInterval = null;
    var itemLoadedAt = 0;
    var busy = false;
    var expired = false;
    var finished = false;
    var strings = {};

    var STRINGKEYS = [
        'loadingnext', 'timeremaining', 'timeexpired', 'processing', 'submitanswer',
        'testcomplete', 'testcomplete_thanks', 'testcomplete_next', 'returntoactivity'
    ];

    /**
     * Start the page.
     *
     * @param {Number} cmId Course module id.
     * @param {Number} attemptId Attempt id.
     * @param {Number} totalItems Questions in a full sitting.
     * @param {Number} secondsLeft Seconds left on the server clock, 0 when untimed.
     */
    function init(cmId, attemptId, totalItems, secondsLeft) {
        cmid = parseInt(cmId, 10);
        attemptid = parseInt(attemptId, 10);
        total = parseInt(totalItems, 10) || 0;
        secondsLeft = parseInt(secondsLeft, 10) || 0;
        timed = secondsLeft > 0;

        var requests = STRINGKEYS.map(function(key) {
            return {key: key, component: 'mod_mhcat'};
        });
        Str.get_strings(requests).then(function(values) {
            STRINGKEYS.forEach(function(key, i) {
                strings[key] = values[i];
            });
            if (timed) {
                restartTimer(secondsLeft);
            }
            loadNextItem();
            return null;
        }).catch(Notification.exception);

        $('#mhcat-submit-btn').on('click', function() {
            submitAnswer();
        });
    }

    /**
     * Restart the countdown from the server's figure.
     *
     * @param {Number} secondsLeft Seconds left on the server clock.
     */
    function restartTimer(secondsLeft) {
        deadline = Date.now() + secondsLeft * 1000;
        if (timerInterval) {
            clearInterval(timerInterval);
        }
        updateTimerDisplay();
        timerInterval = setInterval(function() {
            updateTimerDisplay();
            if (secondsRemaining() <= 0) {
                clearInterval(timerInterval);
                timerInterval = null;
                onTimeExpired();
            }
        }, 1000);
    }

    /**
     * Seconds left before the deadline, never below zero.
     *
     * @return {Number}
     */
    function secondsRemaining() {
        return Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
    }

    /**
     * Show the time left, colored as the end nears.
     */
    function updateTimerDisplay() {
        var left = secondsRemaining();
        var mins = Math.floor(left / 60);
        var secs = left % 60;
        var el = $('#mhcat-timer');
        el.empty()
            .append($('<strong>').text(strings.timeremaining + ' '))
            .append(document.createTextNode(mins + ':' + (secs < 10 ? '0' : '') + secs));
        el.removeClass('text-danger text-warning');
        if (left <= 60) {
            el.addClass('text-danger');
        } else if (left <= 180) {
            el.addClass('text-warning');
        }
    }

    /**
     * Stop answering when the time runs out.
     *
     * At 0:00 the selected answer is still sent: the server accepts it inside its
     * grace period. Then the next request makes the server close the attempt.
     */
    function onTimeExpired() {
        if (finished || expired) {
            return;
        }
        expired = true;
        $('#mhcat-submit-btn').prop('disabled', true);
        $('#mhcat-feedback').empty().append(
            $('<div class="alert alert-warning">').text(strings.timeexpired)
        );
        if (busy) {
            return;
        }
        if ($('input[name="answer"]:checked').length > 0) {
            submitAnswer();
        } else {
            loadNextItem();
        }
    }

    /**
     * Ask the server for the next item, or learn that the attempt is over.
     */
    function loadNextItem() {
        if (finished) {
            return;
        }
        busy = true;
        $('#mhcat-submit-btn').hide();
        $('#mhcat-question-container').empty().append(
            $('<div class="mhcat-loading">').text(strings.loadingnext)
        );

        Ajax.call([{
            methodname: 'mod_mhcat_get_next_item',
            args: {cmid: cmid, attemptid: attemptid}
        }])[0].then(function(response) {
            busy = false;
            if (response.finished) {
                showComplete();
                return null;
            }
            if (response.total) {
                total = response.total;
            }
            showItem(response);
            if (timed) {
                restartTimer(response.timeleft);
            }
            return null;
        }).catch(onFailure);
    }

    /**
     * Show a served item.
     *
     * @param {Object} response The item as mod_mhcat_get_next_item returns it.
     */
    function showItem(response) {
        expired = false;
        $('#mhcat-question-container').html(response.questionhtml);
        $('#mhcat-submit-btn').text(strings.submitanswer).show().prop('disabled', true)
            .data('itemid', response.itemid);
        $('#mhcat-feedback').empty();

        Str.get_string('itemof', 'mod_mhcat', {current: response.itemnum, max: total}).then(function(text) {
            $('#mhcat-status').text(text);
            return null;
        }).catch(Notification.exception);

        var pct = total > 0 ? Math.round(((response.itemnum - 1) / total) * 100) : 0;
        $('#mhcat-progressbar').css('width', pct + '%').attr('aria-valuenow', pct);

        itemLoadedAt = Date.now();

        $(document).off('change.mhcat').on('change.mhcat', 'input[name="answer"]', function() {
            if (!expired) {
                $('#mhcat-submit-btn').prop('disabled', false);
            }
            $('.mhcat-option').removeClass('selected');
            $(this).closest('.mhcat-option').addClass('selected');
        });
        $(document).off('click.mhcat').on('click.mhcat', '.mhcat-option', function(e) {
            if (e.target.tagName === 'INPUT') {
                return;
            }
            $(this).find('input[type="radio"]').prop('checked', true).trigger('change');
        });
    }

    /**
     * Send the selected answer for the item on screen.
     */
    function submitAnswer() {
        if (busy || finished) {
            return;
        }
        var selected = $('input[name="answer"]:checked');
        if (selected.length === 0) {
            return;
        }
        busy = true;

        var answerid = parseInt(selected.val(), 10);
        var itemid = $('#mhcat-submit-btn').data('itemid');
        var responsetime = itemLoadedAt > 0 ? (Date.now() - itemLoadedAt) : 0;
        // The server works out the position from its own stored option order;
        // this value is kept only as page-side evidence.
        var answerposition = $('input[name="answer"]').index(selected);

        $('#mhcat-submit-btn').prop('disabled', true).text(strings.processing);

        Ajax.call([{
            methodname: 'mod_mhcat_submit_response',
            args: {
                cmid: cmid,
                attemptid: attemptid,
                itemid: itemid,
                answerid: answerid,
                responsetime: responsetime,
                answerposition: answerposition
            }
        }])[0].then(function(response) {
            busy = false;
            if (response.finished) {
                showComplete();
            } else {
                loadNextItem();
            }
            return null;
        }).catch(onFailure);
    }

    /**
     * Handle a failed request, recovering where the attempt has only moved on.
     *
     * @param {Object} ex The exception from the web service call.
     */
    function onFailure(ex) {
        busy = false;
        var code = ex && ex.errorcode ? ex.errorcode : '';
        if (code === 'err_attemptclosed' || code === 'err_closed') {
            showComplete();
            return;
        }
        if (code === 'err_busy' || code === 'err_itemnotserved') {
            // Another request already moved the attempt on; ask the server where it stands.
            loadNextItem();
            return;
        }
        Notification.exception(ex);
    }

    /**
     * Replace the question area with the end-of-test card.
     */
    function showComplete() {
        finished = true;
        if (timerInterval) {
            clearInterval(timerInterval);
            timerInterval = null;
        }
        $('#mhcat-timer').hide();
        $('#mhcat-status').empty();
        $('#mhcat-question-container').hide();
        $('#mhcat-submit-btn').hide();
        $('#mhcat-feedback').hide();
        $('#mhcat-progressbar').css('width', '100%').attr('aria-valuenow', 100);

        var url = M.cfg.wwwroot + '/mod/mhcat/view.php?id=' + cmid;
        var card = $('<div class="card mhcat-result-card"><div class="card-body text-center"></div></div>');
        card.find('.card-body')
            .append($('<h2 class="mb-3">').text(strings.testcomplete))
            .append($('<p class="lead">').text(strings.testcomplete_thanks))
            .append($('<p class="text-muted">').text(strings.testcomplete_next))
            .append($('<div class="mt-4">').append(
                $('<a class="btn btn-primary">').attr('href', url).text(strings.returntoactivity)
            ));
        $('#mhcat-results').empty().append(card).show();
    }

    return {
        init: init
    };
});
