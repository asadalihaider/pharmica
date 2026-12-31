//! One open copy of the shell per Windows user: the second start shows the window that is
//! already open. The database stays safe with two copies (SYN-3); two windows only confuse.
#![cfg(any(windows, test))]

use std::fs::{File, TryLockError};
use std::path::Path;

/// Takes the lock file; None when another copy holds it. Windows frees it when that copy ends,
/// however it ends.
fn take(path: &Path) -> std::io::Result<Option<File>> {
    let file = File::options()
        .create(true)
        .truncate(false)
        .write(true)
        .open(path)?;
    match file.try_lock() {
        Ok(()) => Ok(Some(file)),
        Err(TryLockError::WouldBlock) => Ok(None),
        Err(TryLockError::Error(e)) => Err(e),
    }
}

/// Keeps the returned lock for as long as the shell runs. When another copy is open, its window
/// comes to the front and this one ends. A copy that is just closing is waited for. A lock that
/// cannot be taken for any other reason never stops the counter from opening.
#[cfg(windows)]
pub fn only_copy(identifier: &str) -> Option<File> {
    let dir = Path::new(&std::env::var_os("APPDATA")?).join(identifier);
    std::fs::create_dir_all(&dir).ok()?;
    for _ in 0..30 {
        match take(&dir.join("open.lock")) {
            Ok(None) => {}
            other => return other.ok().flatten(),
        }
        if show_open_window() {
            break;
        }
        std::thread::sleep(std::time::Duration::from_millis(100));
    }
    std::process::exit(0)
}

/// Brings the other copy's window to the front; false when it has none.
#[cfg(windows)]
fn show_open_window() -> bool {
    use windows::core::w;
    use windows::Win32::UI::WindowsAndMessaging::{
        FindWindowW, IsIconic, SetForegroundWindow, ShowWindowAsync, SW_RESTORE,
    };
    unsafe {
        let Ok(window) = FindWindowW(w!("Tauri Window"), w!("PharmicaPro POS")) else {
            return false;
        };
        if IsIconic(window).as_bool() {
            let _ = ShowWindowAsync(window, SW_RESTORE);
        }
        let _ = SetForegroundWindow(window);
    }
    true
}

#[cfg(test)]
#[allow(non_snake_case)]
mod tests {
    use super::take;

    #[test]
    fn test_SYN_2_second_copy_waits_until_the_first_ends() {
        let path = std::env::temp_dir().join(format!("pharmica-open-{}", uuid::Uuid::new_v4()));
        let first = take(&path).unwrap();
        assert!(first.is_some());
        assert!(take(&path).unwrap().is_none(), "already open");
        drop(first);
        assert!(take(&path).unwrap().is_some(), "free once the first ended");
        std::fs::remove_file(path).unwrap();
    }
}
