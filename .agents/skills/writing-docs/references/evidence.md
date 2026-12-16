# Why these rules

Researched 2026-11-02. **E** is empirical (a study or survey), **P** is observed
practice, **O** is expert opinion. The studies are small and mostly about API
docs, none covers IoT or self-hosting, and none measures "wanting to read". Use
judgment where a rule does not fit.

| Rule | Evidence | Source |
| --- | --- | --- |
| Correctness before polish | **E** 323 IBM software professionals ranked ambiguous, incomplete and incorrect content above presentation problems | [Uddin & Robillard 2015](https://www.cs.mcgill.ca/~martin/papers/ieeesw2015.pdf) |
| Keep docs current | **E** 93% of sampled GitHub respondents had observed incomplete or outdated docs (self-report) | [Open Source Survey 2017](https://opensourcesurvey.org/2017/) |
| Organize by reader and task | **E** Reworked API docs, including use-case structure, raised task accuracy from 74% to 86% with 22 developers; a bundle of guidelines, and total time did not improve significantly | [Meng et al. 2020](https://mangold-international.com/resources/meng-et-al-optimizing-api-documentation-2020.pdf) |
| Navigation is not the doc types | **E** 11 developers reported an unclear split between content categories as a barrier | [Meng et al. 2019](https://sigdoc.acm.org/cdq/how-developers-use-api-documentation-an-observation-study/) |
| One page type per page | **O** Four kinds of doc serve four needs; structure should emerge from the content | [Diátaxis](https://diataxis.fr/foundations/), [how to use it](https://diataxis.fr/how-to-use-diataxis/) |
| Name the reader | **O** Supply what this audience needs and lacks | [Google](https://developers.google.com/tech-writing/one/audience) |
| Answer first, skimmable | **E** Concise, scannable text improved task time and memory (about 10 people per condition, 1997); people scan unformatted text in an F pattern | [Morkes & Nielsen](https://www.nngroup.com/articles/concise-scannable-and-objective-how-to-write-for-the-web/), [NN/g](https://www.nngroup.com/articles/f-shaped-pattern-reading-web-content/) |
| Complete examples | **E** Developers started from sample code, and placeholders blocked copy-and-paste. **O** Samples should be complete and tested | [Meng et al. 2019](https://sigdoc.acm.org/cdq/how-developers-use-api-documentation-an-observation-study/), [Google](https://developers.google.com/tech-writing/two/sample-code) |
| Warnings beside the step | **E** Opportunistic developers start from code and skip overviews | [Meng et al. 2019](https://sigdoc.acm.org/cdq/how-developers-use-api-documentation-an-observation-study/) |
| Plain words, field terms kept | **E** Readers recalled 65% vs 33% after a B2B rewrite (one case study); nearly a quarter of the open source community reads English less than very well | [NN/g](https://www.nngroup.com/articles/legibility-readability-comprehension/), [Open Source Survey 2017](https://opensourcesurvey.org/2017/) |
| Style details | **O** "You", active voice, conditions before instructions | [Google](https://developers.google.com/style/highlights) |
| Fast first success | **O** A tutorial should give success within about thirty minutes | [Kaplan-Moss 2009](https://jacobian.org/2009/nov/10/what-to-write/) |
| Diagrams at the useful level | **O** Context and container diagrams suffice for most teams; dynamic diagrams number one scenario | [C4](https://c4model.com/diagrams), [dynamic](https://c4model.com/diagrams/dynamic) |
| One source per fact, near the code | **O** Keep docs near the code and give each source a separate scope | [Write the Docs](https://www.writethedocs.org/guide/writing/docs-principles/) |
| No empty sections | **O** Improve in small published steps | [Diátaxis](https://diataxis.fr/how-to-use-diataxis/) |

Page locations and the terms in the skill come from this repo's layout and code,
not from research. Sources were read through a summarizing fetch tool, except the
Uddin and Meng 2020 PDFs, which were read as extracted text.
