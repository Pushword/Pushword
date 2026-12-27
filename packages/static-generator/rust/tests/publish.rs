//! Edge cases of the publication worker, through its public entry point.

use pushword_html_minifier::publish::run;
use std::fs;
use std::path::{Path, PathBuf};

const PAGE: &str = "<!DOCTYPE html><html><body><p>a   b</p></body></html>";

fn sandbox(name: &str) -> PathBuf {
    let path = std::env::temp_dir().join(format!("pw-publish-it-{}-{name}", std::process::id()));
    let _ = fs::remove_dir_all(&path);
    fs::create_dir_all(&path).unwrap();
    path
}

/// Publishes one document and returns the error message it was acknowledged with.
fn publish(operation: &str, destination: &Path, document: &[u8]) -> String {
    let job = serde_json::json!({
        "id": 1, "operation": operation, "destination": destination, "previous": null,
        "algorithms": ["gzip"], "brotli_quality": 7, "reuse_brotli": true,
    })
    .to_string();
    let mut frame = u32::try_from(job.len()).unwrap().to_le_bytes().to_vec();
    frame.extend(u32::try_from(document.len()).unwrap().to_le_bytes());
    frame.extend(job.bytes());
    frame.extend(document);

    let mut output = Vec::new();
    run(frame.as_slice(), &mut output).unwrap();
    String::from_utf8(output.split_off(8)).unwrap()
}

#[test]
fn a_verbatim_job_writes_the_document_untouched() {
    let directory = sandbox("verbatim");
    let destination = directory.join("page.html");

    assert_eq!(publish("none", &destination, PAGE.as_bytes()), "");
    assert_eq!(fs::read(&destination).unwrap(), PAGE.as_bytes());
    assert!(directory.join("page.html.gz").exists());
    fs::remove_dir_all(directory).unwrap();
}

#[test]
fn every_operation_php_can_name_is_supported() {
    let directory = sandbox("operations");
    for operation in [
        "minify_html",
        "minify_html4_with_escaped_uris",
        "minify_html5",
        "minify_html5_with_xml_prefixes",
    ] {
        let destination = directory.join(operation);
        assert_eq!(publish(operation, &destination, PAGE.as_bytes()), "");
        assert!(destination.exists(), "{operation}");
    }
    fs::remove_dir_all(directory).unwrap();
}

#[test]
fn a_document_that_is_not_utf8_is_left_to_php() {
    let directory = sandbox("encoding");
    let destination = directory.join("page.html");

    assert_ne!(publish("minify_html5", &destination, b"<p>\xff</p>"), "");
    assert!(!destination.exists());
    fs::remove_dir_all(directory).unwrap();
}

#[cfg(unix)]
#[test]
fn a_symbolic_link_is_never_followed() {
    let directory = sandbox("symlink");
    let target = directory.join("target");
    let destination = directory.join("page.html");
    fs::write(&target, "untouched").unwrap();
    std::os::unix::fs::symlink(&target, &destination).unwrap();

    assert_eq!(
        publish("none", &destination, PAGE.as_bytes()),
        "destination is a symbolic link"
    );
    assert_eq!(fs::read_to_string(&target).unwrap(), "untouched");
    fs::remove_dir_all(directory).unwrap();
}

#[cfg(unix)]
#[test]
fn a_rewritten_page_keeps_its_permissions() {
    use std::os::unix::fs::PermissionsExt;

    let directory = sandbox("permissions");
    let destination = directory.join("page.html");
    fs::write(&destination, "old").unwrap();
    fs::set_permissions(&destination, fs::Permissions::from_mode(0o640)).unwrap();

    assert_eq!(publish("none", &destination, PAGE.as_bytes()), "");
    let mode = fs::metadata(&destination).unwrap().permissions().mode();
    assert_eq!(mode & 0o777, 0o640);
    fs::remove_dir_all(directory).unwrap();
}
