"use client";

import { useEffect } from "react";
import { useLocale } from "next-intl";
import type { EnglishDictionary } from "./en-dictionary";

const ATTRIBUTE_NAMES = ["aria-label", "title", "placeholder", "alt"] as const;
const SKIP_SELECTOR = [
  "script",
  "style",
  "noscript",
  "code",
  "pre",
  "textarea",
  "input",
  "select",
  "[data-no-translate]",
  ".notranslate",
  "[translate='no']",
].join(",");

function normalize(value: string): string {
  return value.replace(/\s+/g, " ").trim();
}

function translate(value: string, dict: EnglishDictionary): string | null {
  const normalized = normalize(value);
  if (!normalized) return null;

  const direct = dict.enPhrases.get(normalized);
  if (direct) return direct;

  for (const [pattern, replacer] of dict.enPatterns) {
    const match = normalized.match(pattern);
    if (match) return replacer(match);
  }

  return null;
}

function shouldSkipNode(node: Node): boolean {
  const parent = node.parentElement;
  return Boolean(parent?.closest(SKIP_SELECTOR));
}

function localizeTextNode(node: Text, dict: EnglishDictionary): void {
  if (shouldSkipNode(node)) return;
  const next = translate(node.nodeValue ?? "", dict);
  if (next) node.nodeValue = next;
}

function localizeElement(element: Element, dict: EnglishDictionary): void {
  if (element.closest(SKIP_SELECTOR)) return;

  for (const attr of ATTRIBUTE_NAMES) {
    const value = element.getAttribute(attr);
    if (!value) continue;
    const next = translate(value, dict);
    if (next) element.setAttribute(attr, next);
  }
}

function localizeTree(root: ParentNode, dict: EnglishDictionary): void {
  if (root instanceof Element) localizeElement(root, dict);

  const elementWalker = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT);
  while (elementWalker.nextNode()) {
    localizeElement(elementWalker.currentNode as Element, dict);
  }

  const textWalker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  while (textWalker.nextNode()) {
    localizeTextNode(textWalker.currentNode as Text, dict);
  }
}

export function GlobalTextLocalizer() {
  const locale = useLocale();

  useEffect(() => {
    if (locale !== "en") return;

    let observer: MutationObserver | null = null;
    let cancelled = false;

    const start = (dict: EnglishDictionary) => {
      if (cancelled) return;

      localizeTree(document.body, dict);

      observer = new MutationObserver((mutations) => {
        if (cancelled) return;

      window.requestAnimationFrame(() => {
        if (cancelled) return;

        for (const mutation of mutations) {
          if (mutation.type === "characterData" && mutation.target instanceof Text) {
            localizeTextNode(mutation.target, dict);
            continue;
          }

          if (mutation.type === "attributes" && mutation.target instanceof Element) {
            localizeElement(mutation.target, dict);
            continue;
          }

          mutation.addedNodes.forEach((node) => {
            if (node instanceof Text) {
              localizeTextNode(node, dict);
            } else if (node instanceof Element) {
              localizeTree(node, dict);
            }
          });
        }
      });
      });

      observer.observe(document.body, {
        childList: true,
        subtree: true,
        characterData: true,
        attributes: true,
        attributeFilter: [...ATTRIBUTE_NAMES],
      });
    };

    const dictionary = import("./en-dictionary");
    const timer = window.setTimeout(() => {
      dictionary.then((loaded) => start(loaded)).catch(() => undefined);
    }, 800);

    return () => {
      cancelled = true;
      window.clearTimeout(timer);
      observer?.disconnect();
    };
  }, [locale]);

  return null;
}
