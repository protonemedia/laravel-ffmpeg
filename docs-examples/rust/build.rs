//! Turns the `rust [Laravel Rust]` examples in the repository's `docs/` into functions that
//! `src/lib.rs` compiles, so the guide cannot drift from the API.
//!
//! Each example becomes the body of an async function that is never called. The
//! function receives the values the guide's examples start from, such as `media`.
//! Lines starting with `# ` are setup that compiles but that the guide hides.

use std::env;
use std::fs;
use std::path::{Path, PathBuf};

/// The values the guide's examples start from, as `docs/introduction.md` and each page's
/// introduction describe them.
const HARNESS: &str = "media: ::laravel_ffmpeg::Media, \
    ffmpeg: ::laravel::container::Inject<::laravel_ffmpeg::laravel::MediaService>, \
    source: &::laravel_ffmpeg::laravel::DiskPath, upload: &::laravel::http::UploadedFile";

fn main() {
    let out = PathBuf::from(env::var_os("OUT_DIR").expect("Cargo sets OUT_DIR"));
    let mut pages = Vec::new();
    let docs = Path::new("../../docs");
    // Watch the pages and section folders, not `docs/` itself, which holds `node_modules`.
    collect(docs, &mut pages);
    pages.sort();

    let mut code = String::new();
    for page in &pages {
        println!("cargo::rerun-if-changed={}", page.display());
        let text = fs::read_to_string(page).expect("readable docs page");
        for (line, example) in examples(&text) {
            let name = page
                .strip_prefix(docs)
                .unwrap_or(page)
                .with_extension("")
                .to_string_lossy()
                .replace(|c: char| !c.is_ascii_alphanumeric(), "_");
            code.push_str(&format!(
                "// {page}:{line}\n#[allow(unused, non_local_definitions, clippy::all)]\nasync fn {name}_{line}({HARNESS}) -> ::laravel::Result<()> {{\n    let _ = {{\n{example}    }};\n    Ok(())\n}}\n\n",
                page = page.display(),
            ));
        }
    }
    fs::write(out.join("documentation.rs"), code).expect("writable OUT_DIR");
}

fn collect(dir: &Path, pages: &mut Vec<PathBuf>) {
    for entry in fs::read_dir(dir)
        .expect("readable docs directory")
        .flatten()
    {
        let path = entry.path();
        let name = entry.file_name();
        if matches!(
            name.to_str(),
            Some("node_modules" | ".vitepress" | "public" | "dist")
        ) {
            continue;
        }
        if path.is_dir() {
            println!("cargo::rerun-if-changed={}", path.display());
            collect(&path, pages);
        } else if path.extension().is_some_and(|ext| ext == "md") {
            pages.push(path);
        }
    }
}

/// Returns each Rust example with the line number of its opening fence.
fn examples(text: &str) -> Vec<(usize, String)> {
    let mut found = Vec::new();
    let mut current: Option<(usize, String)> = None;
    for (index, line) in text.lines().enumerate() {
        match &mut current {
            None if line.starts_with("```rust") => current = Some((index + 1, String::new())),
            Some(_) if line.starts_with("```") => found.extend(current.take()),
            Some((_, code)) => {
                // Hidden setup lines follow rustdoc: `# code` or a lone `#`. The docs site strips them.
                let line = if line == "#" {
                    ""
                } else {
                    line.strip_prefix("# ").unwrap_or(line)
                };
                code.push_str(line);
                code.push('\n');
            }
            None => {}
        }
    }
    assert!(current.is_none(), "unclosed Rust fence in the docs");
    found
}
