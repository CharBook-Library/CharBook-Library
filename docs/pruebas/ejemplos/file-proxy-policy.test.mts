import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { allowsPrivateFileDestination, isAllowedFileTarget, needsReaderSession } from "../lib/server/file-proxy-policy.ts";
import { safeLocalReturnPath } from "../lib/server/oauth-policy.ts";

const apiUrl = "http://localhost:8000";

describe("isAllowedFileTarget", () => {
  it("allows only known file routes on the exact API origin", () => {
    assert.equal(
      isAllowedFileTarget(new URL("http://localhost:8000/api/books/demo/file-proxy"), apiUrl),
      true,
    );
    assert.equal(
      isAllowedFileTarget(
        new URL("http://localhost:8000/api/books/demo/file-proxy-signed?expires=1&signature=x"),
        apiUrl,
      ),
      true,
    );
    assert.equal(
      isAllowedFileTarget(new URL("http://localhost:8000/api/chapters/42/file-proxy"), apiUrl),
      true,
    );
    assert.equal(isAllowedFileTarget(new URL("http://localhost:8000/api/users"), apiUrl), false);
  });

  it("rejects arbitrary loopback ports and hostname lookalikes", () => {
    assert.equal(
      isAllowedFileTarget(new URL("http://localhost:5432/api/books/demo/file-proxy"), apiUrl),
      false,
    );
    assert.equal(
      isAllowedFileTarget(new URL("http://127.0.0.1:8000/api/books/demo/file-proxy"), apiUrl),
      false,
    );
    assert.equal(
      isAllowedFileTarget(new URL("http://localhost.attacker.test/api/books/demo/file-proxy"), apiUrl),
      false,
    );
  });

  it("rejects credentials, fragments and wildcard R2 hosts", () => {
    assert.equal(
      isAllowedFileTarget(new URL("http://user:pass@localhost:8000/api/books/demo/file-proxy"), apiUrl),
      false,
    );
    assert.equal(
      isAllowedFileTarget(new URL("http://localhost:8000/api/books/demo/file-proxy#fragment"), apiUrl),
      false,
    );
    assert.equal(
      isAllowedFileTarget(new URL("https://attacker.r2.dev/file.pdf"), apiUrl),
      false,
    );
  });

  it("supports explicitly configured exact HTTPS origins", () => {
    const target = new URL("https://files.charbook.example/book.pdf");
    assert.equal(
      isAllowedFileTarget(target, apiUrl, "https://files.charbook.example"),
      true,
    );
    assert.equal(
      isAllowedFileTarget(target, apiUrl, "http://files.charbook.example"),
      false,
    );
  });
});

describe("needsReaderSession", () => {
  it("sends the reader session only to the private book route of the API", () => {
    const privateUrl = new URL("http://localhost:8000/api/books/demo/file-proxy-private?expires=1&u=5&v=x&signature=y");
    assert.equal(isAllowedFileTarget(privateUrl, apiUrl), true);
    assert.equal(needsReaderSession(privateUrl, apiUrl), true);
    assert.equal(needsReaderSession(new URL("http://localhost:8000/api/books/demo/file-proxy"), apiUrl), false);
    assert.equal(needsReaderSession(new URL("http://localhost:8000/api/books/demo/file-proxy-signed"), apiUrl), false);
    assert.equal(needsReaderSession(new URL("http://localhost:8000/api/chapters/42/file-proxy"), apiUrl), false);
  });

  it("never sends the session to another host", () => {
    assert.equal(
      needsReaderSession(new URL("https://files.charbook.example/api/books/demo/file-proxy-private"), apiUrl),
      false,
    );
    assert.equal(
      needsReaderSession(new URL("http://localhost.attacker.test/api/books/demo/file-proxy-private"), apiUrl),
      false,
    );
    assert.equal(
      needsReaderSession(new URL("http://localhost:8000/api/books/demo/file-proxy-private/extra"), apiUrl),
      false,
    );
  });
});

describe("allowsPrivateFileDestination", () => {
  it("serves private files only to the reader's own fetch requests", () => {
    assert.equal(allowsPrivateFileDestination("empty"), true);
    assert.equal(allowsPrivateFileDestination(null), true);
    assert.equal(allowsPrivateFileDestination("document"), false);
    assert.equal(allowsPrivateFileDestination("iframe"), false);
    assert.equal(allowsPrivateFileDestination("embed"), false);
    assert.equal(allowsPrivateFileDestination("object"), false);
  });
});

describe("safeLocalReturnPath", () => {
  it("accepts local paths and rejects protocol-relative redirects", () => {
    assert.equal(safeLocalReturnPath("/biblioteca?tab=leyendo"), "/biblioteca?tab=leyendo");
    assert.equal(safeLocalReturnPath("//attacker.test/path"), "/");
    assert.equal(safeLocalReturnPath("https://attacker.test/path"), "/");
    assert.equal(safeLocalReturnPath(null), "/");
  });

  it("rejects ambiguous or non-navigation targets", () => {
    assert.equal(safeLocalReturnPath("javascript:void(0)"), "/");
    assert.equal(safeLocalReturnPath("/\\example.test"), "/");
    assert.equal(safeLocalReturnPath("/.//example.test"), "/");
  });

  it("preserves the path, query and fragment of a local destination", () => {
    assert.equal(
      safeLocalReturnPath("/ajustes/seguridad?tab=2fa#sesiones"),
      "/ajustes/seguridad?tab=2fa#sesiones",
    );
  });
});
