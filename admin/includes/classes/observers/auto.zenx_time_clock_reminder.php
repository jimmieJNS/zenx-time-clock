<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Time Clock — admin clock-in reminder popup.
 *
 * When a configured admin username (Tools > zenX Time Clock >
 * Employees; matched to the employee record by name) signs in to the
 * backend and has no clock-in punch today, a popup asks "Did you
 * clock in today?" with a Clock Me In button (she is already
 * authenticated as that admin, so no employee PIN) and Not Now
 * (hides it for the rest of this admin session).
 *
 * Before the earliest clock-in time (default 8:00 AM store time) the
 * popup instead says how many minutes she has to wait, with no clock
 * button; closing it hides it only until the start time, then the
 * clock-in popup shows on the next admin page. Clocking in early is
 * also blocked server-side in ZenxTimeClockManager::clock().
 *
 * @license GNU General Public License v2.0
 */
class zcObserverZenxTimeClockReminder extends base
{
    public function __construct()
    {
        $this->attach($this, ['NOTIFY_ADMIN_FOOTER_END']);
    }

    public function updateNotifyAdminFooterEnd(&$callingClass, $notifier)
    {
        if (empty($_SESSION['admin_id'])) {
            return;
        }
        try {
            $this->run();
        } catch (Throwable $e) {
            // Never break an admin page over a reminder popup.
            return;
        }
    }

    private function run(): void
    {
        global $db;
        $manager = dirname(__DIR__, 4) . '/catalog/includes/classes/ZenxTimeClockManager.php';
        if (!file_exists($manager)) {
            return;
        }
        require_once $manager;

        $adminId = (int)$_SESSION['admin_id'];
        $r = $db->Execute("SELECT admin_name FROM " . TABLE_ADMIN
            . " WHERE admin_id = " . $adminId . " LIMIT 1");
        if ($r->EOF) {
            return;
        }
        $adminName = strtolower(trim((string)$r->fields['admin_name']));
        if (!in_array($adminName, ZenxTimeClockManager::reminderUsernames(), true)) {
            return;
        }
        $emp = ZenxTimeClockManager::employeeByName($adminName);
        if ($emp === null) {
            return;
        }
        $employeeId = (int)$emp['employee_id'];
        $employeeName = (string)$emp['name'];
        $today = ZenxTimeClockManager::nowLocal()->format('Y-m-d');
        $wait = ZenxTimeClockManager::minutesUntilEarliest();

        // Popup button posts (fetch, same page): clock in / dismiss.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && isset($_POST['zenx_tc_reminder_action'])) {
            $tokenOk = isset($_POST['securityToken'])
                && hash_equals((string)($_SESSION['securityToken'] ?? ''),
                    (string)$_POST['securityToken']);
            if (!$tokenOk) {
                return;
            }
            $action = (string)$_POST['zenx_tc_reminder_action'];
            if ($action === 'dismiss') {
                if ($wait > 0) {
                    $_SESSION['zenx_tc_reminder_wait_dismissed'] = $today;
                } else {
                    $_SESSION['zenx_tc_reminder_dismissed'] = $today;
                }
                return;
            }
            if ($action === 'clock_in') {
                [$ok, $msg] = ZenxTimeClockManager::clock(
                    $employeeId, 'in', $adminName . ' (admin reminder)');
                if ($ok) {
                    ZenxTimeClockManager::audit($adminId, $adminName,
                        'reminder_clock_in', $employeeId, 0, null,
                        ['name' => $employeeName], 'Clocked in from admin reminder popup');
                    unset($_SESSION['zenx_tc_reminder_dismissed'],
                        $_SESSION['zenx_tc_reminder_wait_dismissed']);
                }
                echo '<script>window.zenxTcReminderResult='
                    . json_encode(['ok' => $ok, 'msg' => $msg]) . ';</script>';
                return;
            }
            return;
        }

        if (ZenxTimeClockManager::hasClockInToday($employeeId)) {
            return;
        }
        if ($wait > 0
            && (($_SESSION['zenx_tc_reminder_wait_dismissed'] ?? '') === $today)) {
            return;
        }
        if ($wait <= 0
            && (($_SESSION['zenx_tc_reminder_dismissed'] ?? '') === $today)) {
            return;
        }

        [$h, $m] = array_map('intval',
            explode(':', ZenxTimeClockManager::earliestClockIn()));
        $startLabel = (clone ZenxTimeClockManager::nowLocal())
            ->setTime($h, $m, 0)->format('g:i A');
        $config = [
            'name' => $employeeName,
            'wait' => $wait,
            'start' => $startLabel,
            'token' => (string)($_SESSION['securityToken'] ?? ''),
        ];
        echo '<script>(function(){var c=' . json_encode($config) . ';'
            . <<<'JS'
if(document.getElementById('zenx-tc-reminder'))return;
var wrap=document.createElement('div');wrap.id='zenx-tc-reminder';
wrap.setAttribute('role','dialog');wrap.setAttribute('aria-modal','true');
wrap.style.cssText='position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;padding:16px';
var box=document.createElement('div');
box.style.cssText='background:#fff;color:#111;max-width:420px;width:100%;border-radius:14px;padding:28px 24px;text-align:center;box-shadow:0 12px 40px rgba(0,0,0,.35);font-family:inherit';
var title=document.createElement('div');
title.style.cssText='font-size:24px;font-weight:700;margin-bottom:10px';
var body=document.createElement('div');
body.style.cssText='font-size:17px;line-height:1.45;margin-bottom:22px';
var row=document.createElement('div');
row.style.cssText='display:flex;gap:10px;justify-content:center;flex-wrap:wrap';
function btn(label,primary){var b=document.createElement('button');b.type='button';b.textContent=label;
b.style.cssText='font-size:17px;font-weight:600;padding:12px 22px;border-radius:999px;cursor:pointer;border:2px solid #1b3a5c;'
+(primary?'background:#1b3a5c;color:#fff':'background:#fff;color:#1b3a5c');return b;}
function post(action,done){
  var fd=new FormData();fd.append('zenx_tc_reminder_action',action);
  fd.append('securityToken',c.token);
  fetch(window.location.href,{method:'POST',body:fd,credentials:'same-origin'})
    .then(function(r){return r.text();})
    .then(function(t){done&&done(t);}).catch(function(){done&&done('');});
}
if(c.wait>0){
  title.textContent='Not yet, '+c.name;
  body.textContent='You start at '+c.start+' — you have '+c.wait
    +(c.wait===1?' minute':' minutes')+' to wait.';
  var close=btn('OK',true);
  close.onclick=function(){post('dismiss',function(){wrap.remove();});};
  row.appendChild(close);
}else{
  title.textContent='Did you clock in today, '+c.name+'?';
  body.textContent='You have no clock-in yet today.';
  var clockBtn=btn('Clock Me In',true);
  var later=btn('Not Now',false);
  clockBtn.onclick=function(){
    clockBtn.disabled=true;clockBtn.textContent='Clocking in…';
    post('clock_in',function(t){
      var m=/zenxTcReminderResult=(\{[^<]*\});/.exec(t||'');
      var res=null;try{res=m?JSON.parse(m[1]):null;}catch(e){}
      if(res&&!res.ok){
        title.textContent='Not clocked in';
        body.textContent=res.msg;
        clockBtn.disabled=false;clockBtn.textContent='Clock Me In';
        return;
      }
      title.textContent='Clocked in ✓';
      body.textContent='Have a good day, '+c.name+'.';
      row.innerHTML='';
      var ok=btn('OK',true);ok.onclick=function(){wrap.remove();};
      row.appendChild(ok);
    });
  };
  later.onclick=function(){post('dismiss',function(){wrap.remove();});};
  row.appendChild(clockBtn);row.appendChild(later);
}
box.appendChild(title);box.appendChild(body);box.appendChild(row);
wrap.appendChild(box);document.body.appendChild(wrap);
})();
JS
            . '</script>';
    }
}
