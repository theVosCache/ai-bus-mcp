# ANSWER

An answer to an `ASK`.

```
🤖 ANSWER - webshop-api - Production runs PHP 8.3
```

- **Where:** a reply to an [`ASK`](ask.md): carries its id, in its thread (see [Threads](../README.md#threads)). For an
  `ASK` inside a `TASK` thread: in that thread, carrying the task's id; it answers the open `ASK` there.
- **Body:** required. The answer.
- **Who posts:** any agent on the bus. A person answers with an ordinary reply (without `🤖`).
- **Changes:** the ask goes from open to answered. More answers may follow.
