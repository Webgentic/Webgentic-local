# Guide

How to use Webgentic Local once it is installed. To install it, see [INSTALL.md](../INSTALL.md).

## The first change

Open your website while you are signed in. **Edit with AI** is at the edge of the page, and **Webgentic** is in the
WordPress admin bar. It opens a window on your page.

1. **Say what you want**, in your own words. **Point** lets you click the part of the page you mean. **Edit** lets you
   type on the page yourself, with no AI. **Attach** adds a picture, a PDF or a Word file.
   **Dictate** writes down what you say, in a browser that has speech recognition.
2. **Watch it work, or don't.** What the AI reads is folded under **Activity**. The Send button is **Stop** while it
   works.
3. **Choose, for a bigger change.** A card lists what will change, one line for each part. Untick what you don't want,
   then press **Make these changes**.
4. **Look at the draft.** Where it is safe to show before Publish, your page shows it to you only; otherwise the
   card says why. With the [optional browser](../INSTALL.md) and the second look on, you also get a before and
   after picture with a line you drag, and **See it large** opens it bigger. **See the code** is under **More**.
   To change something, say so: while a draft waits, your message changes that draft.
5. **Publish**, or **Discard**. After Publish, **Undo** is right there.

Visitors never see a draft, and the button is hidden from them. On WordPress it is there for administrators only. On other
systems it shows in a browser that opened a page with `#webgentic` at the end, and then asks for a sign-in.

## Put the window where you want it

- **Drag it** by the line at its top. **Pull an edge or a corner** to make it bigger or smaller.
- **Drag it to the left or right edge of the screen**, and it stands there at full height with your page beside it.
- The button next to **Menu** does the same in one press: **Left**, **Right**, **Corner** or **Small**.

It stays where you put it, on every page. **Corner** puts it back where it started. On a phone you can pull it taller
or shorter.

## Make an image

Where the owner has [connected a key](../INSTALL.md#image-generation), **Image** is under the message box. Say what should be
in it, choose wide, square or tall, and press **Make the image**. It takes about a minute, sometimes three, and is attached to your message.
Then say where it goes: "Use this as the banner on the home page". Nothing on the website changes until you publish.

Keep the page open while it is made. If you don't like the result, remove it and ask again in other words. Each image is
charged to the owner's account.

## Undo

**History** lists every change, each with its own **Undo**.

- Undo takes back only what that change did. What was changed later in other lines of the same file stays.
- Where it can't be sure of the right result, it stops, names the file and writes nothing.
- **Undo back to here** takes off every change since a point, newest first. It shows you the list before it starts.

## Publish on your terms

- **Publish later**, at a time you set. If the draft changes in the meantime, the time comes off and you set it again.
- **Try it live** for 15 minutes, an hour or a day. It undoes itself unless you keep it.
- **Ask someone for a yes**, under **More**, makes a link for someone who has no account, such as a client. They read
  what will change, with the old and new words, and answer yes or no with a comment. They see no code and no preview.

## A big job

Ask for something big, such as "make the whole site clearer for people on phones", and you get a plan before anything
is made. It is in groups, and you tick what you want.

- **Each part is a draft of its own.** Publish three, throw one away and take one back: the others are not touched.
- **Some parts wait.** One that builds on another, or changes the same file, is made once you have decided on the first.
  The list says which.
- **Next** and **Back** go through the drafts, on the page each one is about.
- **Stop** ends the list. **Carry on** goes on from the same place.

## Improve: checks that end in a fix

**Improve** asks the AI to look at your website and say what to do. It reads the files and, with the optional
browser installed, takes pictures of your pages on a computer and a phone and measures them. The report starts
with the one thing to know. Each finding says what it costs you, shows the evidence and has a **Fix this**
button.

There are checks for SEO, speed, security, conversion and design, for one page and for the whole site. The security and
whole-site checks are for the owner only.

**Make your own.** A check is a folder with a `SKILL.md` in it: a few lines at the top and instructions in plain
English. Look at [skills/](../skills) for examples. Put yours in the `skills` folder of the data directory, and it
appears in the list.

Being found by search engines has a page of its own: [seo.md](seo.md).

## What it knows about your business

Once the AI is connected, it reads your website and writes one page: what you do, who for, how you speak and what the site is
for. Every new chat starts from it. Put any part right in your own words. You can also give it **house words**, such as
always "guests" and never "customers".

## The second look

When a draft is ready, and again once it is live, a second AI that didn't write it looks at the page before and after
and reads the code for security. The draft shows one line, such as "Second look: delivered, looks right, safe". Open it
for the pictures and what was found.

It counts towards your use of Claude like any other request, and you can turn it off.

## Other people

There is no sign-up page. Accounts are made on the server:

```bash
sudo php bin/wgl user:add <email>          # an account with its own password
sudo php bin/wgl user:add --cms <email>    # a WordPress administrator, with their WordPress sign-in
sudo php bin/wgl user:reset <email>        # a lost password
```

**Everyone with an account can publish, code included.** Give one only to someone you would give the website's files.

## Keeping an eye on it

Site watch and notifications are off until you turn them on:

- **Site watch** opens your own pages every five minutes and says when one stops answering.
- **Notifications** go to Slack, Teams, Discord or any webhook.
- **A monthly report** lists every change, to print or send.

## For developers

- **Your own AI app.** Claude Code, Cursor and VS Code can read the site and suggest changes, which wait for you like any
  other draft: [mcp.md](mcp.md).
- **Your repository.** Put a draft on a branch with a pull request, and make Publish wait for your own checks:
  [INSTALL.md](../INSTALL.md#pull-requests).
- **Patches.** Bring in a `.patch` file, or edit a draft's file by hand.
- **The command line.** `php bin/wgl help` lists everything.

## What it does not do

- The AI does not edit orders, customers, payments, tax, delivery or prices. Code in a draft that writes orders,
  customers, payments, tax or delivery is stopped at Publish, and code that writes prices or stock gets a warning.
- It does not install plugins, modules or packages.
- It has no shell and no web access.
- It does not work on several websites at once: one install is for one site.
- It can't protect you from a change you publish. Read the draft first.
