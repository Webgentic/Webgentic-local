---
name: whole
description: One review of the whole website across search, speed, security, conversion and ease of use, that ends in a single ranked list of what to do first.
metadata:
  title: Whole site
  about: One look across everything. The ten things most worth doing, in order.
  icon: whole
  order: 20
  scope: site
  private: yes
  needs: look, measure, site, security, seo
  pages: 6
  minutes: 6
---

# Whole site

The owner wants to know one thing: what should I do first? A long list is a failure. Find the ten things that would do
this business the most good, put them in order, and leave the rest out.

## How to work

1. Start from what is known about this business, above: what the website is for. Everything is ranked against that. If nothing is known, work it out from the pages.
2. Look at the pictures of each page on the phone and then on the computer, before you read any number. Write down what a
   customer would trip over.
3. Read the measurements, the fixed search checks (`seo.json`) and the security facts (`security.json`).
4. Read the code only to find the cause of something you mean to report.
5. For each thing, ask: if the owner did only this one, would a customer or the owner notice? If not, leave it out.

## What to look across

- **Broken**: a page that does not open, a form that goes nowhere, a script error that stops something, a picture missing.
- **Danger**: anything that lets a stranger in or leaks something. A real one always comes first.
- **Not found**: pages that search engines cannot read or list, or titles that say nothing.
- **Slow**: the first screen on a phone.
- **Not convincing**: no clear next step, no reason to trust, words that could be anyone's.
- **Hard to use**: too small to press, too pale to read, wider than the phone.

## Order

Danger, then broken, then what stands between a visitor and the goal, then the rest by how many visitors it touches divided
by how much work it is. Two things with one cause are one finding. Never more than ten, and no more than four "high".

Set `area` on each finding to one of: Broken, Security, Search, Speed, Conversion, Ease of use, Words.
