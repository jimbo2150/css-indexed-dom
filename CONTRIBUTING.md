# Contributing to `jimbo2150/css-indexed-dom`

Thank you for contributing! All contributions are licensed under the **Apache License, Version 2.0**.

## Requirements

- PHP 8.4+ with `ext-dom` enabled
- Composer 2.x

## Setup

```bash
git clone https://github.com/jimbo2150/css-indexed-dom.git
cd css-indexed-dom
composer install
composer check
```

## Development Workflow

1. Read [AGENTS.md](AGENTS.md) for architectural invariants (Selectors Level 4 parity, Euler-tour gap indexing, and `Dom\NodeList` constraints).
2. Follow TDD: add unit or integration tests (including differential parity tests against native `Dom\HTMLDocument` where applicable) before modifying `src/`.
3. Ensure every PHP file begins with `<?php\n\ndeclare(strict_types=1);`.
4. Run the full quality gate before opening a pull request:
   - `composer validate --strict`
   - `composer cs-check`
   - `composer stan` (PHPStan level `max`)
   - `composer test` (PHPUnit 11/12)
