# Try Ordo on your computer

A test store with Ordo, sample products, customers, orders and three campaigns. It runs only on your computer.
Emails do not go out, they land in a test mailbox.

**You need:** [Docker](https://docs.docker.com/get-docker/) with 3 GB of free memory, and 6 GB of free disk space.

## Start

```bash
docker compose up -d --wait
```

The first start downloads the store (about 5 GB on disk). When the command ends, the store is ready.

| What | Address |
| --- | --- |
| Store | <http://localhost:8090> |
| Admin panel | <http://localhost:8090/admin> (login `demo`, password `ordo-demo-123`) |
| Test mailbox | <http://localhost:8091> |

## See a campaign work

1. **Welcome a new customer.** Create an account in the store. The welcome email lands in the test mailbox.
2. **Discount for a forgotten cart.** When you create the account, tick "Sign Up for Newsletter": Ordo sends promotional
   emails only to customers who agreed to them. Put a product in the cart and leave it. In 2 to 4 minutes you get a
   reminder and an email with a discount code.
3. **Thank for a big order.** Order the standing desk. You get a thank-you email, and the customer gets the tag
   `big-order`. For this one, too, the customer must have joined the newsletter.

Emails can take up to a minute right after the store starts.

You can also sign in as a sample customer: `anna@example.com`, password `ordo-Demo-123`. The sample customers have joined the newsletter.

The campaigns are in the admin panel under **Ordo Automation → Campaigns**. Open one to see it in the editor.

## Stop and remove

```bash
docker compose stop      # stop, keep the data
docker compose down      # remove the store and its data
```

This store is only for testing. Do not put it on a public server.
