//! Compiles every `rust [Laravel Rust]` example in the repository's `docs/`, which `build.rs` extracts.
//! `cargo build` compiles them; the functions are never called.

include!(concat!(env!("OUT_DIR"), "/documentation.rs"));

// The application's models, policies and jobs, which the examples import from `crate`.

mod models {
    use laravel::auth::{Authenticatable, RememberToken};
    use laravel::db::Json;
    use laravel::hash::PasswordHash;
    use laravel_ffmpeg::playback::DiskInventory;

    #[laravel::model::model]
    pub struct Lesson {
        pub id: i64,
        pub owner_id: i64,
        #[serde(skip)]
        pub hls_playback: Option<Json<DiskInventory>>,
    }

    #[derive(Clone, Debug, Authenticatable)]
    pub struct User {
        pub id: u64,
        password: Option<PasswordHash>,
        remember_token: Option<RememberToken>,
    }
}

mod policies {
    use crate::models::{Lesson, User};

    pub struct LessonPolicy;

    #[laravel::auth::policy]
    impl LessonPolicy {
        pub fn view(user: &User, lesson: &Lesson) -> bool {
            i64::try_from(user.id) == Ok(lesson.owner_id)
        }
    }
}

mod jobs {
    #[derive(laravel::queue::Queueable)]
    pub struct NotifyLessonReady {
        pub lesson_id: i64,
    }

    #[laravel::queue::job]
    impl NotifyLessonReady {
        async fn handle(self) -> laravel::Result<()> {
            Ok(())
        }
    }
}
