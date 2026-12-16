# Page templates

Replace each `<...>`. Delete sections that do not apply.

## How-to

````markdown
---
title: <Verb + object, for example "Connect a Raspberry Pi to your backend">
description: <One sentence: the result, for whom>
---

<One or two sentences: what you will have when done, and when another page fits better.>

## Before you start

- <Access, tools and versions, each with a link to get it>
- <If measured: "About N minutes."> <State any risk: "This restarts the client.">

## Steps

1. <Imperative step. State a condition before the instruction.>

   ```bash
   <complete, tested command; explain any value the reader must change>
   ```

   You should see: `<exact output>`

## Check that it worked

<One observable result, in the UI or a log.>

## If it did not work

**<Exact error or symptom>**: <cause>. <Fix.>

## Limits

<What this does not do today, stated plainly.>

## Next

- <The next task>
- <Why it works this way: link to an explanation page>
````

## Tutorial

````markdown
---
title: <The outcome, for example "Your first compartment open, no hardware">
description: <What the reader will have done, and how long it takes>
---

<What you will build and see working, in two sentences. About <N> minutes.>

## What you need

- <Only what this path requires, each with a link>

## 1. <First visible milestone>

<One instruction at a time, with no choices. Explain only what is needed to continue.>

```bash
<complete, tested command>
```

You should see: `<exact output>`

## 2. <Next visible milestone>

## What you just did

<Name the parts of the system the reader touched, and link to the explanation.>

## Next

- <The real task this prepares them for>
````

## Explanation

```markdown
---
title: <Subject, for example "How opening a compartment works">
description: <The question this page answers>
---

<Answer the question in three sentences or fewer.>

## The path of one <thing>

<A numbered diagram of one real scenario, then one short paragraph per step.>

## States and what they mean

| State | Meaning | What to do |
| --- | --- | --- |

## Why it works this way

<Two or three trade-offs, each linking its ADR.>

## Limits

<What it does not do today, stated plainly.>

## Go deeper

- Contract: <link to the canonical source>
- Task: <related how-to>
```

## Reference

```markdown
---
title: <The thing described, for example "Locker client configuration">
description: <What is covered, and the source it was checked against>
---

<One sentence: what this lists and where the canonical source lives.>

## <Group>

| Name | Type | Default | Meaning |
| --- | --- | --- | --- |
```
