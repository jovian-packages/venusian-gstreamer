# Venusian GStreamer

[![Tests](https://github.com/jovian-packages/venusian-gstreamer/actions/workflows/tests.yml/badge.svg)](https://github.com/jovian-packages/venusian-gstreamer/actions/workflows/tests.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/jovian/venusian-gstreamer.svg)](https://packagist.org/packages/jovian/venusian-gstreamer)
[![Total Downloads](https://img.shields.io/packagist/dt/jovian/venusian-gstreamer.svg)](https://packagist.org/packages/jovian/venusian-gstreamer)
[![License](https://img.shields.io/packagist/l/jovian/venusian-gstreamer.svg)](LICENSE)

## About Venusian GStreamer

> **Note:** This repository contains the GStreamer media player for the Venusian framework. If you want to build an application using Venusian, visit the main [Venusian skeleton repository](https://github.com/VenusianPHP/venusian).

Venusian GStreamer plays video and audio through GStreamer's own player, `playbin`, through [ext-gstreamer](https://github.com/php-io-extensions/gstreamer), all in the Laravel-like syntax you already know.

Got a file on disk, or an mp4 on a web server? Hand the player its URI and it loads paused at the start, buffers what it needs, and tells you when it plays, pauses, reaches the end or cannot play it, with GStreamer's own reason. Seeks land on the time you ask for, and looping never stops the picture.

The player draws nothing itself: you name the video sink, and the picture goes wherever that sink puts it. It knows no toolkit, and every call stays on your PHP thread: watch its bus file descriptor in your own event loop and let it dispatch when there is news.

Building with Venusian GTK? Set `gtk.video.driver` to `gstreamer` and every video view plays through this player, straight into a `GtkPicture`.

Venusian GStreamer runs on Linux and macOS.

> **Built with AI assistance.** This package was developed LLM-assisted — not vibe-coded. Generated code was deliberately prompted and reviewed by a professional software engineer. See [AI-assisted development](#ai-assisted-development).

## Learning Venusian GStreamer

Venusian GStreamer has documentation and guides on the [Venusian website](https://venusian.projectsaturnstudios.com/docs/0.11.x/ecosystem/jovian/venusian-gstreamer/overview).

## AI-assisted development

This codebase was built with LLM assistance under human direction. Prompts, reviews, and architectural decisions were owned by a professional software engineer — the model accelerates drafting and exploration; it does not replace judgment on APIs, dependency direction, or what ships.

## Contributing

Thank you for considering contributing to Venusian GStreamer! The contribution guide can be found in the [Venusian documentation](https://venusian.projectsaturnstudios.com/docs/contributions).

## Code of Conduct

In order to ensure that the Venusian community is welcoming to all, please review and abide by the [Code of Conduct](https://venusian.projectsaturnstudios.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/jovian-packages/venusian-gstreamer/security/policy) on how to report security vulnerabilities.

## License

Venusian GStreamer is open-sourced software licensed under the [MIT license](LICENSE).
