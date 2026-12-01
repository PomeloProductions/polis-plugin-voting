# Changelog

## [0.2.0](https://github.com/PomeloProductions/polis-plugin-voting/compare/v0.1.0...v0.2.0) (2026-12-01)


### Features

* apply consumer score/count statistics per ballot item on recordVote ([b93bf0b](https://github.com/PomeloProductions/polis-plugin-voting/commit/b93bf0bf239c53b57795c18b951b4d56e5058be5))
* apply consumer score/count statistics per ballot item on recordVote ([10228df](https://github.com/PomeloProductions/polis-plugin-voting/commit/10228df4a4eefd8e1e7920cab0dd471beac80126))
* promote per-ballot consumer statistics to main (cut v0.2.0) ([b3fb2f2](https://github.com/PomeloProductions/polis-plugin-voting/commit/b3fb2f2365639b1171467574565dd74a52a0ae66))

## 0.1.0 (2026-11-30)


### Features

* bulk-seed candidate rankings + pair-eligibility hook for consumer strategies ([f4097e1](https://github.com/PomeloProductions/polis-plugin-voting/commit/f4097e158dfc1677655cf774f5ea8d5570284733))
* declare voting tallies as polis-laravel Statistics (Phase 4) ([bd6fd2f](https://github.com/PomeloProductions/polis-plugin-voting/commit/bd6fd2f09ac0766d1f10d31e71ddf4267855b336))
* entity-agnostic head-to-head voting engine (Phase 1 backend) ([318e427](https://github.com/PomeloProductions/polis-plugin-voting/commit/318e427b31c0d19eb81c4d223712403c09cf2560))
* entity-agnostic voting engine with a voting-method abstraction ([a13cd3a](https://github.com/PomeloProductions/polis-plugin-voting/commit/a13cd3a6a702dc5ff461fe9a852506f618155f0b))
* extract BallotCreationStrategy hook and decouple engine from VotingSystem enum ([b3223a2](https://github.com/PomeloProductions/polis-plugin-voting/commit/b3223a2e24360ed16760c58ce66b49efa3db18c0))
* persist incremental item ranks instead of re-sorting on read ([d3f18a6](https://github.com/PomeloProductions/polis-plugin-voting/commit/d3f18a6ec6e68f2adb7ac2ffbeeb3d9e5f4cfaf3))
* recompute item_rankings from active ballots ([1f0f636](https://github.com/PomeloProductions/polis-plugin-voting/commit/1f0f636b8c07248f8aac15e9964922b0d4550cb2))
* reshape voting_comparisons into ballot + ballot_items(score) model ([53afe8e](https://github.com/PomeloProductions/polis-plugin-voting/commit/53afe8ecd5a680bb6a9ad120c2ca3241736a1e2a))


### Bug Fixes

* annotate VotingSession::$method so PHPStan sees the accessor ([864925c](https://github.com/PomeloProductions/polis-plugin-voting/commit/864925c18a1a3d485884365817cd569cc77691a6))
* make the ranking seed idempotent under concurrent session starts ([8fd04fd](https://github.com/PomeloProductions/polis-plugin-voting/commit/8fd04fd53e475a45f71a355dd7ba02aee6bcbad2))
* require PHP 8.4 and polis-laravel &gt;=0.16 (statistics hook floor) ([96a7372](https://github.com/PomeloProductions/polis-plugin-voting/commit/96a7372e1bb88400a297b9b537447691790eb51f))
* **voting:** chunk ranking seed + rank writes for large lists ([5fc8674](https://github.com/PomeloProductions/polis-plugin-voting/commit/5fc8674219447f808e776ce9e203d0cfdd738304))


### Code Refactoring

* **voting:** make the plugin a generic, entity-agnostic voting engine ([fb0b408](https://github.com/PomeloProductions/polis-plugin-voting/commit/fb0b40816f90c88af765d0ead571dcb6ed47249f))


### Continuous Integration

* add release-please release pipeline ([dcc294a](https://github.com/PomeloProductions/polis-plugin-voting/commit/dcc294a97a628b1f60c512faee064314ca70897c))
* pin release-please target-branch to main ([dfb9fd5](https://github.com/PomeloProductions/polis-plugin-voting/commit/dfb9fd532efbe5dc62f8c43691346626209ca8e0))
