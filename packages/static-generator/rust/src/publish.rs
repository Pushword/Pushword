//! Turns rendered HTML into published files off the PHP process: minify, compare,
//! write, compress. PHP keeps every document until it is acknowledged, and publishes
//! itself whatever this worker could not.

use crate::operation;
use serde::Deserialize;
use std::error::Error;
use std::fs;
use std::io::{self, BufReader, Read, Write};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::path::{Path, PathBuf};
use std::sync::mpsc::{Receiver, sync_channel};
use std::sync::{Mutex, PoisonError};
use std::thread;

/// PHP refuses larger documents too; a corrupt length must not allocate gigabytes.
const MAX_PART_BYTES: u32 = 64 * 1024 * 1024;

/// PHP renders one page at a time, so a few threads already outrun it. Several PHP
/// processes share the machine, each with its own worker.
const MAX_THREADS: usize = 4;

/// Matches the window PHP asks the zstd command for: browsers refuse larger ones.
const ZSTD_WINDOW_LOG: u32 = 23;

/// Known to PHP, which removes what a killed worker leaves behind.
const TEMPORARY_SUFFIX: &str = ".pw-tmp";

#[derive(Clone, Copy, Deserialize, PartialEq, Eq, Debug)]
#[serde(rename_all = "lowercase")]
pub enum Algorithm {
    Brotli,
    Gzip,
    Zstd,
}

impl Algorithm {
    fn extension(self) -> &'static str {
        match self {
            Self::Brotli => ".br",
            Self::Gzip => ".gz",
            Self::Zstd => ".zst",
        }
    }

    fn compress(self, content: &[u8], brotli_quality: u32) -> io::Result<Vec<u8>> {
        match self {
            Self::Brotli => {
                let mut output = Vec::with_capacity(content.len() / 4);
                brotli::CompressorWriter::new(&mut output, 64 * 1024, brotli_quality, 22)
                    .write_all(content)?;
                Ok(output)
            }
            Self::Gzip => {
                let level = libdeflater::CompressionLvl::new(9)
                    .map_err(|_| io::Error::other("unsupported gzip level"))?;
                let mut compressor = libdeflater::Compressor::new(level);
                let mut output = vec![0; compressor.gzip_compress_bound(content.len())];
                let length = compressor
                    .gzip_compress(content, &mut output)
                    .map_err(io::Error::other)?;
                output.truncate(length);
                Ok(output)
            }
            Self::Zstd => {
                let mut compressor = zstd::bulk::Compressor::new(zstd::DEFAULT_COMPRESSION_LEVEL)?;
                compressor.window_log(ZSTD_WINDOW_LOG)?;
                compressor.compress(content)
            }
        }
    }
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Job {
    id: u32,
    /// `none` publishes the document as it is.
    operation: String,
    destination: PathBuf,
    /// The same page in the previous export, whose compressed files are worth keeping.
    previous: Option<PathBuf>,
    algorithms: Vec<Algorithm>,
    brotli_quality: u32,
    reuse_brotli: bool,
    #[serde(skip)]
    document: Vec<u8>,
}

fn suffixed(path: &Path, suffix: &str) -> PathBuf {
    let mut name = path.as_os_str().to_owned();
    name.push(suffix);
    name.into()
}

fn write_atomically(path: &Path, content: &[u8]) -> io::Result<()> {
    let temporary = suffixed(path, TEMPORARY_SUFFIX);
    let written = fs::write(&temporary, content).and_then(|()| {
        if let Ok(existing) = fs::metadata(path) {
            fs::set_permissions(&temporary, existing.permissions())?;
        }
        fs::rename(&temporary, path)
    });
    if written.is_err() {
        // The first error is the one to report.
        let _ = fs::remove_file(&temporary);
    }
    written
}

fn publish(job: Job) -> Result<(), Box<dyn Error>> {
    let content = if job.operation == "none" {
        job.document
    } else {
        let minifier = operation(&job.operation).ok_or("unsupported operation")?;
        minifier(std::str::from_utf8(&job.document)?).into_bytes()
    };

    if fs::symlink_metadata(&job.destination).is_ok_and(|file| file.is_symlink()) {
        return Err("destination is a symbolic link".into());
    }
    if fs::read(&job.destination).is_ok_and(|current| current == content) {
        return Ok(());
    }

    if let Some(directory) = job.destination.parent() {
        fs::create_dir_all(directory)?;
    }
    write_atomically(&job.destination, &content)?;

    let unchanged = job
        .previous
        .as_deref()
        .filter(|previous| fs::read(previous).is_ok_and(|bytes| bytes == content));
    for &algorithm in &job.algorithms {
        let target = suffixed(&job.destination, algorithm.extension());
        let reusable = unchanged
            .filter(|_| job.reuse_brotli || algorithm != Algorithm::Brotli)
            .and_then(|previous| fs::read(suffixed(previous, algorithm.extension())).ok())
            .filter(|bytes| !bytes.is_empty());
        let compressed = match reusable {
            Some(bytes) => bytes,
            None => algorithm.compress(&content, job.brotli_quality)?,
        };
        write_atomically(&target, &compressed)?;
    }
    Ok(())
}

/// Acknowledges a job: its id, then the length of an error message, empty on success.
fn acknowledge(output: &Mutex<impl Write>, id: u32, error: &str) -> io::Result<()> {
    let mut frame = Vec::with_capacity(8 + error.len());
    frame.extend_from_slice(&id.to_le_bytes());
    frame.extend_from_slice(&u32::try_from(error.len()).unwrap_or(0).to_le_bytes());
    frame.extend_from_slice(error.as_bytes());
    let mut output = output.lock().unwrap_or_else(PoisonError::into_inner);
    output.write_all(&frame)?;
    output.flush()
}

fn serve(jobs: &Mutex<Receiver<Job>>, output: &Mutex<impl Write>) {
    loop {
        let received = jobs.lock().unwrap_or_else(PoisonError::into_inner).recv();
        let Ok(job) = received else {
            return;
        };
        let id = job.id;
        let error = match catch_unwind(AssertUnwindSafe(|| publish(job))) {
            Ok(Ok(())) => String::new(),
            Ok(Err(error)) => error.to_string(),
            Err(_) => "the worker panicked on this document".to_owned(),
        };
        if acknowledge(output, id, &error).is_err() {
            return; // PHP is gone, and so is whoever would read the next one.
        }
    }
}

fn read_part(input: &mut impl Read, length: u32) -> Result<Vec<u8>, Box<dyn Error>> {
    if length > MAX_PART_BYTES {
        return Err("oversized request".into());
    }
    let mut part = vec![0; length as usize];
    input.read_exact(&mut part)?;
    Ok(part)
}

/// A frame is two little-endian lengths, the JSON job, then the raw document.
fn read_job(input: &mut impl Read) -> Result<Option<Job>, Box<dyn Error>> {
    let mut lengths = [0; 8];
    if input.read(&mut lengths[..1])? == 0 {
        return Ok(None);
    }
    input.read_exact(&mut lengths[1..])?;
    let [a, b, c, d, e, f, g, h] = lengths;
    let job = read_part(input, u32::from_le_bytes([a, b, c, d]))?;
    let mut job: Job = serde_json::from_slice(&job)?;
    job.document = read_part(input, u32::from_le_bytes([e, f, g, h]))?;
    Ok(Some(job))
}

/// Publishes documents until the end of the input, then finishes those in progress.
pub fn run(input: impl Read, output: impl Write + Send) -> Result<(), Box<dyn Error>> {
    let threads = thread::available_parallelism().map_or(1, |count| count.get().min(MAX_THREADS));
    let mut input = BufReader::with_capacity(256 * 1024, input);
    let output = Mutex::new(output);
    // Bounded: PHP waits rather than filling this process with documents.
    let (sender, receiver) = sync_channel(threads * 2);
    let receiver = Mutex::new(receiver);
    thread::scope(|scope| {
        for _ in 0..threads {
            scope.spawn(|| serve(&receiver, &output));
        }
        let read = (|| {
            while let Some(job) = read_job(&mut input)? {
                sender.send(job)?;
            }
            Ok(())
        })();
        drop(sender);
        read
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    const PAGE: &str = "<!DOCTYPE html><html><body><p>à   é</p></body></html>";

    struct Sandbox(PathBuf);

    impl Sandbox {
        fn new(name: &str) -> Self {
            let path =
                std::env::temp_dir().join(format!("pw-publish-{}-{name}", std::process::id()));
            fs::create_dir_all(&path).unwrap();
            Self(path)
        }

        fn file(&self, name: &str) -> PathBuf {
            self.0.join(name)
        }
    }

    impl Drop for Sandbox {
        fn drop(&mut self) {
            let _ = fs::remove_dir_all(&self.0);
        }
    }

    fn frame(job: &serde_json::Value, document: &str) -> Vec<u8> {
        let job = job.to_string();
        let mut frame = u32::try_from(job.len()).unwrap().to_le_bytes().to_vec();
        frame.extend(u32::try_from(document.len()).unwrap().to_le_bytes());
        frame.extend(job.bytes());
        frame.extend(document.bytes());
        frame
    }

    fn job(id: u32, destination: &Path, previous: Option<&Path>) -> serde_json::Value {
        serde_json::json!({
            "id": id, "operation": "minify_html5", "destination": destination, "previous": previous,
            "algorithms": ["zstd", "brotli", "gzip"], "brotli_quality": 7, "reuse_brotli": true,
        })
    }

    fn acknowledgements(output: &[u8]) -> Vec<(u32, String)> {
        let mut result = Vec::new();
        let mut rest = output;
        while let Some((lengths, tail)) = rest.split_first_chunk::<8>() {
            let id = u32::from_le_bytes(lengths[..4].try_into().unwrap());
            let length = u32::from_le_bytes(lengths[4..].try_into().unwrap()) as usize;
            result.push((id, String::from_utf8(tail[..length].to_vec()).unwrap()));
            rest = &tail[length..];
        }
        result.sort();
        result
    }

    fn publish_all(frames: &[Vec<u8>]) -> Vec<(u32, String)> {
        let mut output = Vec::new();
        run(frames.concat().as_slice(), &mut output).unwrap();
        acknowledgements(&output)
    }

    #[test]
    fn a_page_is_minified_written_and_compressed() {
        let sandbox = Sandbox::new("fresh");
        let destination = sandbox.file("blog/page.html");
        assert_eq!(
            publish_all(&[frame(&job(7, &destination, None), PAGE)]),
            [(7, String::new())]
        );

        let expected = crate::minify_html5(PAGE);
        assert_ne!(expected, PAGE);
        assert_eq!(fs::read_to_string(&destination).unwrap(), expected);
        let mut plain = Vec::new();
        brotli::Decompressor::new(fs::File::open(suffixed(&destination, ".br")).unwrap(), 4096)
            .read_to_end(&mut plain)
            .unwrap();
        assert_eq!(plain, expected.as_bytes());
        let zst = fs::read(suffixed(&destination, ".zst")).unwrap();
        assert_eq!(
            zstd::decode_all(zst.as_slice()).unwrap(),
            expected.as_bytes()
        );
        let gz = fs::read(suffixed(&destination, ".gz")).unwrap();
        let mut plain = vec![0; expected.len()];
        libdeflater::Decompressor::new()
            .gzip_decompress(&gz, &mut plain)
            .unwrap();
        assert_eq!(plain, expected.as_bytes());
        assert_eq!(
            fs::read_dir(sandbox.file("blog")).unwrap().count(),
            4,
            "no temporary file is left"
        );
    }

    #[test]
    fn an_unchanged_page_keeps_the_compressed_files_of_the_previous_export() {
        let sandbox = Sandbox::new("reuse");
        let previous = sandbox.file("previous.html");
        fs::write(&previous, crate::minify_html5(PAGE)).unwrap();
        fs::write(suffixed(&previous, ".br"), "old brotli").unwrap();
        fs::write(suffixed(&previous, ".gz"), "").unwrap();

        let reused = sandbox.file("reused.html");
        let other_quality = sandbox.file("other-quality.html");
        let changed = sandbox.file("changed.html");
        let mut recompressed = job(2, &other_quality, Some(&previous));
        recompressed["reuse_brotli"] = false.into();
        publish_all(&[
            frame(&job(1, &reused, Some(&previous)), PAGE),
            frame(&recompressed, PAGE),
            frame(&job(3, &changed, Some(&previous)), &PAGE.replace('é', "e")),
        ]);

        assert_eq!(fs::read(suffixed(&reused, ".br")).unwrap(), b"old brotli");
        assert_ne!(
            fs::read(suffixed(&reused, ".gz")).unwrap(),
            b"",
            "an empty file is not worth keeping"
        );
        assert_ne!(
            fs::read(suffixed(&other_quality, ".br")).unwrap(),
            b"old brotli"
        );
        assert_ne!(fs::read(suffixed(&changed, ".br")).unwrap(), b"old brotli");
    }

    #[test]
    fn a_page_already_published_is_left_alone() {
        let sandbox = Sandbox::new("identical");
        let destination = sandbox.file("page.html");
        fs::write(&destination, PAGE).unwrap();
        let mut verbatim = job(1, &destination, None);
        verbatim["operation"] = "none".into();
        publish_all(&[frame(&verbatim, PAGE)]);

        assert!(!suffixed(&destination, ".br").exists());
    }

    #[test]
    fn a_failed_page_is_reported_without_stopping_the_others() {
        let sandbox = Sandbox::new("failure");
        let blocked = sandbox.file("file");
        fs::write(&blocked, "").unwrap();
        let mut unknown = job(2, &sandbox.file("unknown.html"), None);
        unknown["operation"] = "minify_xhtml".into();
        let published = sandbox.file("published.html");
        let result = publish_all(&[
            frame(&job(1, &blocked.join("page.html"), None), PAGE),
            frame(&unknown, PAGE),
            frame(&job(3, &published, None), PAGE),
        ]);

        assert_ne!(result[0].1, "");
        assert_eq!(result[1].1, "unsupported operation");
        assert_eq!(result[2], (3, String::new()));
        assert!(published.exists());
    }

    #[test]
    fn a_broken_frame_ends_the_worker() {
        let sandbox = Sandbox::new("broken");
        let whole = frame(&job(1, &sandbox.file("page.html"), None), PAGE);
        assert!(run(&whole[..whole.len() - 1], Vec::new()).is_err());
        assert!(run([255; 8].as_slice(), Vec::new()).is_err());
        assert!(run([].as_slice(), Vec::new()).is_ok());
    }
}
