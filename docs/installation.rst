Installation
============

Install with Composer:

.. code-block:: bash

   composer require infocyph/pathwise:^4.3

Requirements:

* PHP 8.4+
* ``league/flysystem`` ``^3.36``
* ``league/flysystem-local`` ``^3.35.3``
* ``psr/log`` ``^3.0.2`` for Pathwise's PSR-3 logger integration surface
* ``ext-fileinfo`` and ``ext-filter``

The local adapter and its transitive ``league/mime-type-detection`` dependency
must support PHP 8.4's explicit nullable parameter declarations. Composer
requires the adapter minimum above and excludes MIME detection versions below
1.17, including during lowest-dependency resolution. PHP 8.4, 8.5 and 8.6
are covered by the hosted stable and lowest-dependency quality suites.

``psr/log`` supplies the PSR-3 interfaces Pathwise exposes in its production
API; it does not install a concrete logger implementation. Applications may
provide any PSR-3-compatible logger implementation when logging is desired.

Optional extensions:

* ``ext-zip`` for ZIP features.
* ``ext-posix`` for richer Unix ownership details.
* ``ext-xmlreader`` and ``ext-simplexml`` for XML helpers.

Runwire is optional for host-composed runtime/request/task integration.
Pathwise does not install or start it for ordinary use. Development requires
Runwire ``^4.0.1`` to verify optional passed-context integration;
``composer install --no-dev`` excludes it. Pathwise's development setup and
release validation do not require a framework. See :doc:`trust-boundaries`.

Optional adapter packages (choose per driver):

* AWS S3: ``league/flysystem-aws-s3-v3`` + ``aws/aws-sdk-php``
* Async AWS S3: ``league/flysystem-async-aws-s3`` + ``async-aws/s3``
* Azure Blob Storage: ``league/flysystem-azure-blob-storage``
* Google Cloud Storage: ``league/flysystem-google-cloud-storage``
* MongoDB GridFS: ``league/flysystem-gridfs``
* SFTP (Pathwise native adapter): ``phpseclib/phpseclib`` 4.0.4+
* FTP: ``league/flysystem-ftp``
* WebDAV: ``league/flysystem-webdav``
* ZIP archive: ``league/flysystem-ziparchive``
* In-memory: ``league/flysystem-memory``
* Read-only wrapper: ``league/flysystem-read-only``
* Path prefixing wrapper: ``league/flysystem-path-prefixing``

See :doc:`storage-adapters` for setup patterns and :doc:`migration-4.3`
for the upgrade contract. Optional driver registration is not evidence that
every provider/SDK combination has passed production qualification.

Where to Use First
------------------

If you are evaluating Pathwise, start with the unified ``PathwiseFacade`` facade, then
drop down to direct module classes as needed.

.. code-block:: php

   use Infocyph\Pathwise\PathwiseFacade;

   $ops = PathwiseFacade::at('/tmp/example.txt')->file();
   $ops->create('initial')->update('updated');
