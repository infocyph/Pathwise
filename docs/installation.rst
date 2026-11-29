Installation
============

Install with Composer:

.. code-block:: bash

   composer require infocyph/pathwise

Requirements:

* PHP 8.4+
* ``league/flysystem`` 3.36+
* ``league/flysystem-local`` 3.25.1+
* ``psr/log`` 3.x for Pathwise's PSR-3 logger integration surface
* ``ext-fileinfo``

The local adapter and its transitive ``league/mime-type-detection`` dependency
must support PHP 8.4's explicit nullable parameter declarations. Composer
requires the adapter minimum above and excludes MIME detection versions below
1.16, including during lowest-dependency resolution.

``psr/log`` supplies the PSR-3 interfaces Pathwise exposes in its production
API; it does not install a concrete logger implementation. Applications may
provide any PSR-3-compatible logger implementation when logging is desired.

Optional extensions:

* ``ext-zip`` for ZIP features.
* ``ext-posix`` for richer Unix ownership details.
* ``ext-xmlreader`` and ``ext-simplexml`` for XML helpers.

Runwire is optional for host-composed runtime/request/task integration.
Pathwise does not install or start it for ordinary use. Development requires
Runwire ``^3.0 || ^4.0.1`` to verify optional passed-context integration;
``composer install --no-dev`` excludes it. Pathwise's development setup and
release validation do not require a framework. See :doc:`trust-boundaries`.

Optional adapter packages (choose per driver):

* AWS S3: ``league/flysystem-aws-s3-v3`` + ``aws/aws-sdk-php``
* Async AWS S3: ``league/flysystem-async-aws-s3`` + ``async-aws/s3``
* Azure Blob Storage: ``league/flysystem-azure-blob-storage``
* Google Cloud Storage: ``league/flysystem-google-cloud-storage``
* MongoDB GridFS: ``league/flysystem-gridfs``
* SFTP: ``league/flysystem-sftp-v3``
* SFTP (V2): ``league/flysystem-sftp-v2``
* FTP: ``league/flysystem-ftp``
* WebDAV: ``league/flysystem-webdav``
* ZIP archive: ``league/flysystem-ziparchive``
* In-memory: ``league/flysystem-memory``
* Read-only wrapper: ``league/flysystem-read-only``
* Path prefixing wrapper: ``league/flysystem-path-prefixing``

See ``storage-adapters`` for setup patterns.

Where to Use First
------------------

If you are evaluating Pathwise, start with the unified ``PathwiseFacade`` facade, then
drop down to direct module classes as needed.

.. code-block:: php

   use Infocyph\Pathwise\PathwiseFacade;

   $ops = PathwiseFacade::at('/tmp/example.txt')->file();
   $ops->create('initial')->update('updated');
