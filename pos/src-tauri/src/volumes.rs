//! Which volume (drive) holds a path, so the journal is never put on the database's own volume
//! (SYN-2, Q-077). Injectable for tests.

use std::path::Path;

pub trait Volumes: Send + Sync {
    /// An identifier of the volume holding `path` (which may not exist yet).
    fn volume_of(&self, path: &Path) -> Result<String, String>;
}

/// The operating system's volumes: the drive of the path on Windows, the device ID elsewhere.
#[derive(Clone, Copy, Debug, Default)]
pub struct SystemVolumes;

impl Volumes for SystemVolumes {
    fn volume_of(&self, path: &Path) -> Result<String, String> {
        // The nearest existing ancestor decides: a file not created yet is on its folder's volume.
        let mut existing = path;
        while !existing.exists() {
            existing = existing
                .parent()
                .ok_or_else(|| format!("{} does not exist", path.display()))?;
        }
        let canonical = existing.canonicalize().map_err(|e| e.to_string())?;
        volume_id(&canonical)
    }
}

#[cfg(windows)]
fn volume_id(canonical: &Path) -> Result<String, String> {
    use std::path::{Component, Prefix};
    match canonical.components().next() {
        Some(Component::Prefix(prefix)) => Ok(match prefix.kind() {
            Prefix::VerbatimDisk(d) | Prefix::Disk(d) => {
                format!("{}:", char::from(d).to_ascii_uppercase())
            }
            _ => prefix.as_os_str().to_string_lossy().to_lowercase(),
        }),
        _ => Err(format!("no volume for {}", canonical.display())),
    }
}

#[cfg(unix)]
fn volume_id(canonical: &Path) -> Result<String, String> {
    use std::os::unix::fs::MetadataExt;
    let metadata = std::fs::metadata(canonical).map_err(|e| e.to_string())?;
    Ok(format!("dev:{}", metadata.dev()))
}
